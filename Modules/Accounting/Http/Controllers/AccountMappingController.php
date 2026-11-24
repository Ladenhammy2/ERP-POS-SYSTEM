<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use Modules\Accounting\Models\AccountMapping;
use Modules\Accounting\Models\Account;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class AccountMappingController extends Controller
{
    /**
     * Event keys the posting engine understands. Keys are resolved as
     * branch-specific override first, then company-level (branch_id = null).
     */
    public const MAPPING_KEYS = [
        'tender.cash' => 'Tender — Cash',
        'tender.bank_transfer' => 'Tender — Bank Transfer',
        'tender.mobile_money' => 'Tender — Mobile Money',
        'tender.card' => 'Tender — Card',
        'tender.cheque' => 'Tender — Cheque',
        'tender.other' => 'Tender — Other',
        'tender.deposit' => 'Tender — Applied customer deposit',
        // AC1 — deliberately NOT seeded in DEFAULT_MAPPINGS: unlinked cash
        // must keep falling to Suspense so the unlinked-payments queue can
        // collect it (PaymentAccountTest enforces this). Mapping it here
        // lets a tenant re-point it at e.g. an "Undeposited Cash" account.
        'tender.cash_unlinked' => 'Tender — Cash not yet linked to an account',
        'tender.store_credit' => 'Tender — Store credit issued/redeemed',
        'sale.customer_deposits' => 'Customer Deposits (liability)',
        'sale.refunds_payable' => 'Refunds Payable (pending non-cash refunds)',
        'sale.receivable' => 'Accounts Receivable (credit sales)',
        'sale.revenue' => 'Sales Revenue',
        'sale.returns' => 'Sales Returns',
        'sale.tax_payable' => 'Tax Payable on sales',
        'sale.cogs' => 'Cost of Goods Sold',
        'sale.inventory' => 'Inventory asset (sales/COGS)',
        'purchase.inventory' => 'Inventory asset (purchases)',
        'purchase.payable' => 'Accounts Payable (purchases)',
        'expense.operating' => 'Operating Expense',
        'expense.payable' => 'Expense Payable',
        'payroll.expense' => 'Payroll Expense',
        'payroll.payable' => 'Payroll Payable',
        'payroll.tax_payable' => 'Payroll Tax Payable',
        'payroll.tender' => 'Payroll payment tender (fallback)',
        'inventory.adjustment' => 'Inventory Adjustments',
        'equity.opening_balance' => 'Opening Balance Equity',
        'system.suspense' => 'Suspense Account (fallback)',
    ];

    public function index(): JsonResponse
    {
        $mappings = AccountMapping::query()
            ->with('account:id,account_number,name,account_type')
            ->get()
            ->keyBy(fn ($m) => $m->key . '|' . ($m->branch_id ?? 0));

        return response()->json([
            'keys' => array_map('__', self::MAPPING_KEYS),
            'data' => $mappings,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'mappings' => ['required', 'array', 'max:200'],
            'mappings.*.key' => ['required', Rule::in(array_keys(self::MAPPING_KEYS))],
            'mappings.*.account_id' => [
                'required',
                Rule::exists('acc_accounts', 'id')->where(function ($q) use ($companyId) {
                    $q->where('company_id', $companyId)
                      ->where('is_active', true)
                      ->where('account_sub_type', 'not like', '%_group');
                }),
            ],
            'mappings.*.branch_id' => ['nullable', \App\Support\TenantRule::exists('branches')],
        ]);

        // Every mapping entry is a write into a specific branch's (or the
        // company-level) posting map — a restricted user may only touch
        // their accessible branches.
        foreach ($validated['mappings'] as $mapping) {
            $branchId = $mapping['branch_id'] ?? null;
            $branchId === null
                ? BranchScope::assertCanViewCompanyLevel()
                : BranchScope::assertCanAccess((int) $branchId);
        }

        // Mappings steer every future posting — redirecting tender.cash or
        // sale.revenue is the highest-leverage write in the module, so each
        // change is audited with its before/after account.
        $old = AccountMapping::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('key', collect($validated['mappings'])->pluck('key'))
            ->get()
            ->keyBy(fn ($m) => $m->key . '|' . ($m->branch_id ?? 0));

        foreach ($validated['mappings'] as $mapping) {
            AccountMapping::updateOrCreate(
                [
                    'company_id' => $companyId,
                    'branch_id' => $mapping['branch_id'] ?? null,
                    'key' => $mapping['key'],
                ],
                ['account_id' => $mapping['account_id']]
            );
        }

        $accountNames = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', collect($validated['mappings'])->pluck('account_id')
                ->merge($old->pluck('account_id'))->filter()->unique())
            ->pluck('name', 'id');

        $changes = [];
        foreach ($validated['mappings'] as $mapping) {
            $previous = $old->get($mapping['key'] . '|' . ($mapping['branch_id'] ?? 0))?->account_id;
            if ((int) $previous === (int) $mapping['account_id']) {
                continue;
            }
            $changes[] = [
                'key' => $mapping['key'],
                'branch_id' => $mapping['branch_id'] ?? null,
                'from' => $previous,
                'to' => (int) $mapping['account_id'],
            ];
        }

        // One audit row per affected branch — a bulk save can span several
        // branches (and company-level), and a session-branch stamp would
        // misattribute changes made for other locations.
        // (Collection keys cast '0' to int — compare numerically.)
        foreach (collect($changes)->groupBy(fn ($c) => (string) ($c['branch_id'] ?? '0')) as $branchKey => $branchChanges) {
            AuditLog::create([
                'company_id' => $companyId,
                'branch_id' => (int) $branchKey === 0 ? null : (int) $branchKey,
                'user_id' => Auth::id(),
                'module' => 'account_mapping',
                'action' => 'updated',
                'subject_type' => 'AccountMapping',
                'subject_id' => null,
                'subject_name' => 'Account mappings',
                'description' => 'Account mappings changed: ' . $branchChanges->map(fn ($c) =>
                    "{$c['key']} → " . ($accountNames[$c['to']] ?? "#{$c['to']}")
                )->implode(', '),
                'old_values' => $branchChanges->mapWithKeys(fn ($c) => [$c['key'] => $c['from']]),
                'new_values' => $branchChanges->mapWithKeys(fn ($c) => [$c['key'] => $c['to']]),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
        }

        return response()->json(['message' => __('Account mappings saved successfully')]);
    }
}
