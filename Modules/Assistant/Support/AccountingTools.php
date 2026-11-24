<?php

namespace Modules\Assistant\Support;

use App\Models\POSbot\Sale;
use Illuminate\Support\Facades\Validator;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\AccountMapping;
use Modules\Accounting\Models\Journal;
use Modules\LoyaltyPromotions\Services\LoyaltyAccountingBridge;

/**
 * Accounting module tools — read-only access to the chart of accounts,
 * posting mappings and journal entries. Also covers the
 * LoyaltyPromotions↔Accounting bridge so cross-module questions
 * ("where does the loyalty discount post?") resolve against real data
 * instead of the model guessing at a "Loyalty Discount" account.
 */
trait AccountingTools
{
    private const ACCOUNTING_TOOLS = [
        'list_accounts' => [
            'description' => 'Accounting module: search the chart of accounts — account number, name, type (asset/liability/equity/income/expense), sub-type, parent group, payment-account flag, active status and posted balance. Use for "which account", "chart of accounts", "CoA", "account code" questions. Requires accounting.view.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Name or number fragment, e.g. "discount", "4300", "loyalty"'],
                'type' => ['type' => 'string', 'enum' => ['all', 'asset', 'liability', 'equity', 'income', 'expense']],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 30'],
            ],
            'permission' => 'accounting.view', 'module' => 'Accounting', 'handler' => 't_list_accounts',
        ],
        'account_mappings' => [
            'description' => 'Accounting module: the posting map — which chart-of-accounts entry each automatic posting event (tenders, sale revenue/discounts/tax/COGS, loyalty expense, purchases, expenses, payroll, register, inventory, equity) is configured to debit or credit. This is where "the loyalty discount posts to account X" is decided. Requires accounting.view.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Filter mapping keys, e.g. "sale", "loyalty", "tender", "payroll"'],
            ],
            'permission' => 'accounting.view', 'module' => 'Accounting', 'handler' => 't_account_mappings',
        ],
        'loyalty_accounting_link' => [
            'description' => 'How the Loyalty & Promotions module posts into Accounting: which CoA account receives loyalty-redemption discounts (the sale.loyalty_expense mapping when configured, otherwise the shared sale.discounts — "Sales Discounts" contra-revenue account), where promotion/ordinary discounts land, totals posted so far, and why customer points wallets are NOT chart-of-accounts entries. Requires loyalty.view or accounting.view.',
            'parameters' => [],
            'permission' => ['loyalty.view', 'accounting.view'], 'module' => 'Accounting', 'handler' => 't_loyalty_accounting_link',
        ],
        'account_journals' => [
            'description' => 'Accounting module: journal entries — filter by source (pos_sale, pos_sale_payment, sales_return, purchase, expense, payroll, stock_adjustment, register, manual), reference/invoice number, or status. Returns entry totals and shows debit/credit lines on request including discount and loyalty lines. Requires journals.view.',
            'parameters' => [
                'source_type' => ['type' => 'string', 'description' => 'e.g. pos_sale, sales_return, expense, payroll, purchase, manual'],
                'reference' => ['type' => 'string', 'description' => 'Invoice/journal/reference number fragment'],
                'status' => ['type' => 'string', 'enum' => ['all', 'posted', 'draft', 'voided']],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 15'],
            ],
            'permission' => 'journals.view', 'module' => 'Accounting', 'handler' => 't_account_journals',
        ],
    ];

    private function t_list_accounts(array $a): array
    {
        $v = Validator::make($a, [
            'search' => 'sometimes|string|max:100',
            'type' => 'sometimes|in:all,asset,liability,equity,income,expense',
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);
        if ($v->fails()) {
            return ['error' => $v->errors()->first()];
        }
        $d = $v->validated();

        $q = Account::query()->with('parent:id,name,account_number');
        if (($d['type'] ?? 'all') !== 'all') {
            $q->where('account_type', $d['type']);
        }
        if (! empty($d['search'])) {
            $s = trim($d['search']);
            $q->where(function ($w) use ($s) {
                $w->where('name', 'like', "%{$s}%")
                    ->orWhere('account_number', 'like', "%{$s}%")
                    ->orWhere('account_sub_type', 'like', "%{$s}%");
            });
        }
        $rows = $q->orderBy('account_number')->limit($d['limit'] ?? 30)->get();

        if ($rows->isEmpty()) {
            return [
                'summary' => 'No chart-of-accounts entries match that filter. The seeded CoA runs 1010–5999 (assets → income → expenses); a name like "Loyalty Discount" only exists if an admin created it manually.',
                'data' => [],
            ];
        }

        return [
            'summary' => $rows->count() . ' account(s): ' . $rows->map(fn ($r) => "{$r->account_number} {$r->name}")->implode(', '),
            'table' => [
                'headers' => ['No.', 'Account', 'Type', 'Sub-type', 'Group', 'Payment acct', 'Status', 'Posted balance'],
                'rows' => $rows->map(fn ($r) => [
                    $r->account_number,
                    $r->name,
                    ucfirst((string) $r->account_type),
                    $r->account_sub_type ?: '—',
                    $r->parent ? "{$r->parent->account_number} {$r->parent->name}" : '—',
                    $r->is_payment_account ? 'Yes' : '—',
                    $r->is_active ? 'Active' : 'Inactive',
                    number_format($r->balance(), 2),
                ])->all(),
            ],
            'actions' => [['type' => 'navigate', 'label' => 'Open Accounting', 'page' => 'accounting']],
            'data' => $rows->map(fn ($r) => [
                'number' => $r->account_number, 'name' => $r->name, 'type' => $r->account_type,
                'sub_type' => $r->account_sub_type, 'payment_account' => (bool) $r->is_payment_account,
                'active' => (bool) $r->is_active, 'posted_balance' => $r->balance(),
            ])->all(),
        ];
    }

    private function t_account_mappings(array $a): array
    {
        $v = Validator::make($a, ['search' => 'sometimes|string|max:60']);
        if ($v->fails()) {
            return ['error' => $v->errors()->first()];
        }
        $d = $v->validated();

        $q = AccountMapping::query()->with('account:id,account_number,name,account_type,is_active');
        if (! empty($d['search'])) {
            $q->where('key', 'like', '%' . trim($d['search']) . '%');
        }
        $rows = $q->orderBy('key')->get();

        if ($rows->isEmpty()) {
            return [
                'summary' => 'No account mappings' . (! empty($d['search']) ? " match \"{$d['search']}\"" : ' are configured') . '. Mappings are managed under Accounting → Settings → Account Mappings (accounting.mappings permission); without them, posting falls back to the seeded defaults or the suspense account.',
                'data' => [],
            ];
        }

        return [
            'summary' => $rows->count() . ' posting mapping(s): ' . $rows->map(fn ($r) => "{$this->accMappingLabel($r->key)} → " . ($r->account ? "{$r->account->account_number} {$r->account->name}" : 'unmapped'))->implode(', '),
            'table' => [
                'headers' => ['Posting event', 'Account', 'Type', 'Status'],
                'rows' => $rows->map(fn ($r) => [
                    $this->accMappingLabel($r->key),
                    $r->account ? "{$r->account->account_number} {$r->account->name}" : '— unmapped —',
                    $r->account ? ucfirst((string) $r->account->account_type) : '—',
                    $r->account ? ($r->account->is_active ? 'Active' : 'Inactive') : '—',
                ])->all(),
            ],
            'actions' => [['type' => 'navigate', 'label' => 'Open Accounting', 'page' => 'accounting']],
            'data' => $rows->map(fn ($r) => [
                'posting_event' => $this->accMappingLabel($r->key),
                'account' => $r->account ? ['number' => $r->account->account_number, 'name' => $r->account->name, 'type' => ucfirst((string) $r->account->account_type)] : null,
            ])->all(),
        ];
    }

    private function t_loyalty_accounting_link(array $a, $user): array
    {
        $companyId = (int) session('current_company_id');
        $key = LoyaltyAccountingBridge::resolveLoyaltyAccountKey($companyId);
        $dedicated = $key === 'sale.loyalty_expense';

        $mapping = AccountMapping::query()
            ->with('account:id,account_number,name,account_type,is_active')
            ->where('key', $key)
            ->first();
        $account = $mapping?->account;

        // Sales-side totals (the columns PostingService reads).
        $loyaltyTotal = (float) Sale::where('status', 'COMPLETED')->sum('loyalty_discount_amount');
        $promoTotal = (float) Sale::where('status', 'COMPLETED')->sum('promotions_discount_amount');

        // Posted journal-side total for the resolved account from POS sales.
        $posted = $account
            ? (float) \Modules\Accounting\Models\JournalLine::where('account_id', $account->id)
                ->whereHas('journal', fn ($q) => $q->where('source_type', 'pos_sale')->where('status', 'posted'))
                ->sum('debit')
            : null;

        $loyaltyEnabled = self::moduleEnabled('LoyaltyPromotions');
        $accountName = $account ? "{$account->account_number} {$account->name}" : 'UNMAPPED (posts to the 5999 suspense account)';

        $keyLabel = $this->accMappingLabel($key);
        $summary = $dedicated
            ? "Loyalty point redemptions debit \"{$accountName}\" via the dedicated loyalty-expense posting — " . number_format($posted ?? 0, 2) . " posted from POS sales so far (sales record " . number_format($loyaltyTotal, 2) . " in loyalty discounts). Promotion and ordinary discounts stay on the shared sales-discounts account separately."
            : "This company has NO dedicated loyalty-expense posting configured, so loyalty point redemptions debit \"{$accountName}\" together with ordinary and promotion discounts ({$keyLabel} → contra-revenue). Split them by pointing the loyalty-expense posting at its own account under Accounting → Settings → Account Mappings (accounting.mappings permission). Posted so far: " . number_format($posted ?? 0, 2) . "; sales record " . number_format($loyaltyTotal, 2) . " loyalty discounts + " . number_format($promoTotal, 2) . " promotion discounts.";

        return [
            'summary' => $summary . ($loyaltyEnabled ? '' : ' (The LoyaltyPromotions module is currently disabled for this company.)'),
            'table' => [
                'headers' => ['Discount kind', 'Posting event', 'Account', 'Where'],
                'rows' => [
                    ['Loyalty points redemption', $keyLabel, $accountName, $dedicated ? 'Dedicated account' : 'Shared with other discounts'],
                    ['Ordinary + promotion discounts', 'sale discounts', $this->accountLabel('sale.discounts'), 'Contra-revenue'],
                    ['Customer points wallets', '—', 'Not a CoA entry', 'Loyalty & Promos → Accounts tab (operational balances, not the ledger)'],
                ],
            ],
            'actions' => [['type' => 'navigate', 'label' => 'Open Accounting', 'page' => 'accounting']],
            'data' => [
                'posting_event' => $keyLabel,
                'dedicated_mapping' => $dedicated,
                'account' => $account ? ['number' => $account->account_number, 'name' => $account->name, 'type' => $account->account_type, 'active' => (bool) $account->is_active] : null,
                'loyalty_discounts_recorded' => $loyaltyTotal,
                'promotion_discounts_recorded' => $promoTotal,
                'posted_to_account_from_pos_sales' => $posted,
                'loyalty_module_enabled' => $loyaltyEnabled,
            ],
        ];
    }

    private function t_account_journals(array $a): array
    {
        $v = Validator::make($a, [
            'source_type' => 'sometimes|string|max:60',
            'reference' => 'sometimes|string|max:100',
            'status' => 'sometimes|in:all,posted,draft,voided',
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);
        if ($v->fails()) {
            return ['error' => $v->errors()->first()];
        }
        $d = $v->validated();

        $q = Journal::query()->with(['lines.account:id,account_number,name'])->orderByDesc('id');
        if (! empty($d['source_type'])) {
            $q->where('source_type', 'like', '%' . trim($d['source_type']) . '%');
        }
        if (! empty($d['reference'])) {
            $ref = trim($d['reference']);
            $q->where(fn ($w) => $w->where('reference_number', 'like', "%{$ref}%")->orWhere('journal_no', 'like', "%{$ref}%"));
        }
        if (($d['status'] ?? 'all') !== 'all') {
            $q->where('status', $d['status']);
        }
        $rows = $q->limit($d['limit'] ?? 15)->get();

        if ($rows->isEmpty()) {
            return ['summary' => 'No journal entries match that filter.', 'data' => []];
        }

        return [
            'summary' => $rows->count() . ' journal(s): ' . $rows->map(fn ($j) => "{$j->journal_no} ({$this->accSourceLabel($j->source_type)}, {$this->posLabel($j->status)})")->implode(', '),
            'table' => [
                'headers' => ['Journal', 'Date', 'Reference', 'Source', 'Status', 'Debit', 'Lines'],
                'rows' => $rows->map(fn ($j) => [
                    $j->journal_no,
                    optional($j->entry_date)->toDateString(),
                    $j->reference_number ?: '—',
                    $this->accSourceLabel($j->source_type),
                    $this->posLabel($j->status),
                    number_format((float) $j->lines->sum('debit'), 2),
                    $j->lines->map(fn ($l) => trim(($l->account ? $l->account->account_number . ' ' : '') . ($l->debit > 0 ? 'Dr ' . number_format((float) $l->debit, 2) : 'Cr ' . number_format((float) $l->credit, 2))))->implode(' · '),
                ])->all(),
            ],
            'actions' => [['type' => 'navigate', 'label' => 'Open Accounting', 'page' => 'accounting']],
            'data' => $rows->map(fn ($j) => [
                'journal_no' => $j->journal_no, 'date' => optional($j->entry_date)->toDateString(),
                'reference' => $j->reference_number, 'source' => $this->accSourceLabel($j->source_type), 'status' => $this->posLabel($j->status),
                'lines' => $j->lines->map(fn ($l) => ['account' => $l->account?->account_number, 'name' => $l->account?->name, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit])->all(),
            ])->all(),
        ];
    }

    private function accountLabel(string $key): string
    {
        $account = AccountMapping::query()->where('key', $key)->first()?->account;

        return $account ? "{$account->account_number} {$account->name}" : 'unmapped → 5999 suspense';
    }

    /**
     * Internal posting-map key (sale.discounts, tender.bank_transfer,
     * sale.loyalty_expense) → English phrase. A curated map for the known
     * keys; anything new de-dots generically so a key never reaches the
     * user verbatim.
     */
    private function accMappingLabel(string $key): string
    {
        $known = [
            'sale.loyalty_expense' => 'loyalty-expense posting',
            'sale.discounts' => 'sales discounts',
        ];
        if (isset($known[$key])) {
            return $known[$key];
        }
        return strtolower(str_replace(['.', '_'], ' ', $key));
    }
}
