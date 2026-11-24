<?php

namespace Modules\Accounting\Http\Controllers;

use Modules\Accounting\Exceptions\ClosedAccountingPeriodException;
use Modules\Accounting\Exceptions\InsufficientBalanceException;
use Modules\Accounting\Exceptions\UnbalancedJournalException;
use App\Http\Controllers\Controller;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\AccountMapping;
use App\Models\HRMbot\AuditLog;
use App\Support\BranchScope;
use App\Support\Idempotent;
use Modules\Accounting\Models\AccPeriod;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\JournalLine;
use App\Models\POSbot\ExpensePayment;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\SalePayment;
use Modules\Accounting\Services\LedgerService;
use Modules\Accounting\Services\PostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Payment accounts — CoA asset accounts flagged is_payment_account
 * (cash drawers, bank accounts, mobile money, gateways). Their balance is
 * the ledger-maintained acc_accounts.current_balance; there is no separate
 * balance table, so the account book is the General Ledger.
 */
class PaymentAccountController extends Controller
{
    public function __construct(private LedgerService $ledger) {}

    /** List payment accounts with live balances + total liquidity. */
    public function index(): JsonResponse
    {
        $accounts = Account::query()
            ->where('is_payment_account', true)
            ->where('is_active', true)
            ->with('branch:id,name')
            ->orderBy('account_number')
            ->get(['id', 'company_id', 'branch_id', 'account_number', 'name', 'account_sub_type', 'bank_account_number', 'current_balance', 'is_active', 'is_system']);

        return response()->json([
            'data' => $accounts,
            'total_liquidity' => (float) $accounts->sum('current_balance'),
        ]);
    }

    /**
     * Deposit money INTO a payment account:
     *   Dr payment account / Cr chosen contra account (equity, income, etc.)
     */
    public function deposit(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'account_id' => ['required', $this->paymentAccountRule($companyId)],
            // Contra restricted to equity/liability — a deposit credited to an
            // income account fabricates revenue straight into the bank.
            'credit_account_id' => [
                'required', 'different:account_id',
                Rule::exists('acc_accounts', 'id')->where(function ($q) use ($companyId) {
                    $q->where('company_id', $companyId)
                      ->where('is_active', true)
                      ->where('account_sub_type', 'not like', '%_group')
                      ->whereIn('account_type', ['equity', 'liability']);
                }),
            ],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'entry_date' => [
                'required', 'date', 'before_or_equal:today',
                'after_or_equal:' . AccPeriod::manualEntryFloor($companyId),
            ],
            'client_request_id' => Idempotent::rule(),
            'memo' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->post($request, $validated, 'deposit', [
            ['account_id' => (int) $validated['account_id'], 'debit' => (float) $validated['amount']],
            ['account_id' => (int) $validated['credit_account_id'], 'credit' => (float) $validated['amount']],
        ], __('Deposit posted successfully'));
    }

    /**
     * Withdraw money FROM a payment account:
     *   Dr chosen contra account / Cr payment account (balance-guarded).
     */
    public function withdraw(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'account_id' => ['required', $this->paymentAccountRule($companyId)],
            // Debit contra: drawings/expenses/asset movements/loan repayment —
            // never income (debiting income hides it).
            'debit_account_id' => [
                'required', 'different:account_id',
                Rule::exists('acc_accounts', 'id')->where(function ($q) use ($companyId) {
                    $q->where('company_id', $companyId)
                      ->where('is_active', true)
                      ->where('account_sub_type', 'not like', '%_group')
                      ->whereIn('account_type', ['asset', 'expense', 'equity', 'liability']);
                }),
            ],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'entry_date' => [
                'required', 'date', 'before_or_equal:today',
                'after_or_equal:' . AccPeriod::manualEntryFloor($companyId),
            ],
            'client_request_id' => Idempotent::rule(),
            'memo' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->post($request, $validated, 'withdrawal', [
            ['account_id' => (int) $validated['debit_account_id'], 'debit' => (float) $validated['amount']],
            ['account_id' => (int) $validated['account_id'], 'credit' => (float) $validated['amount']],
        ], __('Withdrawal posted successfully'), guardBalance: true);
    }

    /**
     * Default payment account per payment method, resolved from the
     * company's tender.* account mappings (branch override first). Only
     * mappings pointing at an active payment account are offered.
     */
    public function methodDefaults(): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        return response()->json(['data' => $this->methodDefaultAccounts($companyId)]);
    }

    /**
     * Payments recorded without an explicit payment account — the
     * UltimatePOS-style "not linked" list, flagged for manual linking.
     * Their journals still post via the tender.* method mapping (or
     * Suspense when unmapped); `current_account` shows where the money
     * currently lands.
     */
    public function unlinked(): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        $defaults = $this->methodDefaultAccounts($companyId);
        $accountNames = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', array_filter($defaults))
            ->pluck('name', 'id');

        $rows = collect();
        // These queries bypass the global scope — apply the branch scope
        // manually so restricted users only see payments from their
        // assigned branches. null = unrestricted, [] = no access.
        $accessible = BranchScope::accessibleIds();
        $inAccessible = fn ($q) => $accessible === null ? $q : $q->whereIn('branch_id', $accessible ?: [-1]);

        $inAccessible(SalePayment::withoutGlobalScopes())
            ->where('company_id', $companyId)
            ->whereNull('payment_account_id')
            ->with(['sale:id,invoice_no,customer_id', 'sale.customer:id,name', 'branch:id,name'])
            ->orderByDesc('payment_date')->orderByDesc('id')
            ->limit(500)->get()
            ->each(fn ($p) => $rows->push($this->unlinkedRow($p, 'pos_sale_payment', 'Sale Payment',
                $p->sale?->invoice_no, $p->sale?->customer?->name ?: 'Walk-in Customer', $defaults, $accountNames)));

        $inAccessible(PurchasePayment::withoutGlobalScopes())
            ->where('company_id', $companyId)
            ->whereNull('payment_account_id')
            ->with(['purchaseOrder:id,po_number,supplier_id', 'purchaseOrder.supplier:id,name'])
            ->orderByDesc('payment_date')->orderByDesc('id')
            ->limit(500)->get()
            ->each(fn ($p) => $rows->push($this->unlinkedRow($p, 'purchase_payment', 'Purchase Payment',
                $p->purchaseOrder?->po_number, $p->purchaseOrder?->supplier?->name, $defaults, $accountNames)));

        $inAccessible(ExpensePayment::withoutGlobalScopes())
            ->where('company_id', $companyId)
            ->whereNull('payment_account_id')
            ->with(['expense:id,expense_number', 'branch:id,name'])
            ->orderByDesc('payment_date')->orderByDesc('id')
            ->limit(500)->get()
            ->each(fn ($p) => $rows->push($this->unlinkedRow($p, 'expense_payment', 'Expense Payment',
                $p->expense?->expense_number, null, $defaults, $accountNames)));

        // Sales-return refunds paid out without an explicit account — the
        // tender credit inside the sales_return journal resolved via the
        // refund_method's tender.* mapping (or Suspense). Linking reposts
        // the return journal with the chosen account.
        $inAccessible(\App\Models\POSbot\SalesReturn::withoutGlobalScopes())
            ->where('company_id', $companyId)
            ->where('status', 'COMPLETED')
            ->where('refund_amount', '>', 0)
            ->whereNull('payment_account_id')
            ->with(['originalSale:id,invoice_no', 'customer:id,name', 'branch:id,name'])
            ->orderByDesc('return_date')->orderByDesc('id')
            ->limit(500)->get()
            ->each(function ($r) use ($rows, $defaults, $accountNames) {
                $defaultId = $defaults[$r->refund_method ?? ''] ?? null;
                $rows->push([
                    'kind' => 'payment',
                    'source_type' => 'sales_return',
                    'source_id' => $r->id,
                    'journal_id' => null,
                    'type' => 'Sales Return Refund',
                    'payment_no' => $r->return_number,
                    'document_no' => $r->originalSale?->invoice_no,
                    'party' => $r->customer?->name ?: 'Walk-in Customer',
                    'payment_method' => $r->refund_method ?? '',
                    'amount' => (float) $r->refund_amount,
                    'payment_date' => optional($r->return_date)->toDateString(),
                    'branch_id' => $r->branch_id,
                    'branch_name' => $r->branch?->name,
                    'current_account' => $defaultId ? ($accountNames[$defaultId] ?? null) : __('Suspense'),
                ]);
            });

        // Suspense journals: operational postings that fell back to the
        // suspense account because an account_key was unmapped. Surface them
        // alongside unlinked payments so they can be reclassified.
        $suspenseAccountId = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('account_sub_type', 'suspense')
            ->value('id');

        if ($suspenseAccountId) {
            $suspenseNets = DB::table('acc_journal_lines')
                ->join('acc_journals', 'acc_journals.id', '=', 'acc_journal_lines.journal_id')
                ->where('acc_journals.company_id', $companyId)
                ->where('acc_journals.status', 'posted')
                ->where('acc_journal_lines.account_id', $suspenseAccountId)
                ->whereNotNull('acc_journals.source_type')
                ->groupBy('acc_journal_lines.journal_id')
                ->select('acc_journal_lines.journal_id', DB::raw('COALESCE(SUM(acc_journal_lines.debit),0) - COALESCE(SUM(acc_journal_lines.credit),0) as net'))
                ->havingRaw('ABS(COALESCE(SUM(acc_journal_lines.debit),0) - COALESCE(SUM(acc_journal_lines.credit),0)) > 0.0001')
                ->get()
                ->keyBy('journal_id')
                ->map(fn ($r) => (float) $r->net);

            Journal::withoutGlobalScopes()
                ->whereIn('id', $suspenseNets->keys()->all())
                ->when($accessible !== null, fn ($q) => $q->whereIn('branch_id', $accessible ?: [-1]))
                ->with('branch:id,name')
                ->orderByDesc('entry_date')
                ->limit(500)
                ->get(['id', 'journal_no', 'source_type', 'source_id', 'reference_number', 'entry_date', 'branch_id'])
                ->each(function ($j) use ($rows, $suspenseNets) {
                    $net = $suspenseNets[$j->id] ?? 0;
                    $rows->push([
                        'kind' => 'suspense',
                        'source_type' => $j->source_type,
                        'source_id' => $j->source_id,
                        'journal_id' => $j->id,
                        'type' => $this->sourceLabel($j->source_type),
                        'payment_no' => $j->journal_no,
                        'document_no' => $j->reference_number,
                        'party' => null,
                        'payment_method' => '',
                        'amount' => abs($net),
                        'payment_date' => optional($j->entry_date)->toDateString(),
                        'branch_id' => $j->branch_id,
                        'branch_name' => $j->branch?->name,
                        'current_account' => 'Suspense',
                    ]);
                });
        }

        return response()->json([
            'data' => $rows->sortByDesc('payment_date')->values(),
            'count' => $rows->count(),
        ]);
    }

    /**
     * Assign (or clear, when account_id is null) a payment's payment account
     * and repost its journal so the tender line moves to the chosen account.
     * Repost is idempotent — no double counting on repeated links.
     */
    public function link(Request $request, PostingService $posting): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'source_type' => ['required', Rule::in(['pos_sale_payment', 'purchase_payment', 'expense_payment', 'sales_return'])],
            'source_id' => ['required', 'integer', 'min:1'],
            'account_id' => ['nullable', $this->paymentAccountRule($companyId)],
        ]);

        $sourceType = $validated['source_type'];
        $models = [
            'pos_sale_payment' => SalePayment::class,
            'purchase_payment' => PurchasePayment::class,
            'expense_payment' => ExpensePayment::class,
            'sales_return' => \App\Models\POSbot\SalesReturn::class,
        ];
        $posters = [
            'pos_sale_payment' => fn ($m) => $posting->postSalePayment($m),
            'purchase_payment' => fn ($m) => $posting->postPurchasePayment($m),
            'expense_payment' => fn ($m) => $posting->postExpensePayment($m),
            'sales_return' => fn ($m) => $posting->postSalesReturn($m),
        ];

        $payment = $models[$sourceType]::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail($validated['source_id']);

        // Branch authorization on the payment's OWN branch (not the session
        // branch): restricted users cannot reassign cash that landed in a
        // branch they can't access, nor company-level (NULL) payments.
        $accessible = BranchScope::accessibleIds();
        abort_unless(
            $accessible === null
                || ($payment->branch_id !== null && in_array((int) $payment->branch_id, $accessible, true)),
            403,
            'This payment belongs to a branch outside your access.'
        );

        $accountId = $validated['account_id'] ?? null;

        // A branch-specific payment account may only be linked by someone who
        // can access that branch.
        if ($accountId) {
            $target = Account::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($accountId);
            if ($target->branch_id !== null) {
                BranchScope::assertCanAccess((int) $target->branch_id);
            }
        }
        $payment->payment_account_id = $accountId;
        $payment->save();

        // The refund row mirrors the return's account — keep them in sync so
        // refund-level lookups and pending-refund payouts see the same link.
        if ($sourceType === 'sales_return' && $payment->refund) {
            $payment->refund->payment_account_id = $accountId;
            $payment->refund->save();
        }

        $journal = $posters[$sourceType]($payment->fresh());

        $account = $accountId ? Account::find($accountId) : null;
        AuditLog::create([
            'company_id' => $companyId,
            'branch_id' => $payment->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'payment_account',
            'action' => $accountId ? 'link' : 'unlink',
            'subject_type' => $models[$sourceType],
            'subject_id' => $payment->id,
            'subject_name' => $payment->payment_no ?? $payment->return_number ?? (string) $payment->id,
            'description' => ($accountId ? "Linked {$sourceType} #{$payment->id} to " : "Unlinked {$sourceType} #{$payment->id} from ")
                . ($account?->name ?? 'method default'),
            'new_values' => ['payment_account_id' => $accountId],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return response()->json([
            'message' => $journal
                ? ($accountId ? __('Payment account linked and journal reposted.') : __('Payment account cleared; journal reposted to the method default.'))
                : __('Account updated, but the journal could not be reposted (closed period?) — it is flagged in the integrity monitor.'),
            'data' => [
                'source_type' => $sourceType,
                'source_id' => $payment->id,
                'payment_account_id' => $accountId,
                'journal_posted' => (bool) $journal,
            ],
        ]);
    }

    /**
     * Reclassify a suspense journal's net suspense balance to a chosen
     * payment account. The original journal is left untouched (immutable);
     * a new correction journal moves the net from Suspense to the target.
     */
    public function linkSuspense(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'journal_id' => ['required', 'integer', 'min:1'],
            'account_id' => ['required', $this->paymentAccountRule($companyId)],
            'client_request_id' => Idempotent::rule(),
        ]);

        if ($existing = Idempotent::existing(Journal::class, $request)) {
            return response()->json([
                'message' => __('Correction already posted.'),
                'data' => $existing->load('lines.account:id,account_number,name'),
                'deduplicated' => true,
            ]);
        }

        $journal = Journal::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('id', $validated['journal_id'])
            ->where('status', 'posted')
            ->firstOrFail();

        // Same gate as link(): restricted users may only reclassify suspense
        // journals inside their branches — the correction posts INTO the
        // journal's own branch.
        $accessible = BranchScope::accessibleIds();
        abort_unless(
            $accessible === null
                || ($journal->branch_id !== null && in_array((int) $journal->branch_id, $accessible, true)),
            403,
            'This journal belongs to a branch outside your access.'
        );

        $suspenseAccountId = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('account_sub_type', 'suspense')
            ->value('id');

        if (! $suspenseAccountId) {
            return response()->json(['message' => __('No suspense account found.')], 422);
        }

        $net = (float) JournalLine::withoutGlobalScopes()
            ->where('journal_id', $journal->id)
            ->where('account_id', $suspenseAccountId)
            ->selectRaw('COALESCE(SUM(debit),0) - COALESCE(SUM(credit),0) as net')
            ->value('net');

        if (abs($net) <= 0.0001) {
            return response()->json(['message' => __('No suspense balance to reclassify.')], 422);
        }

        $targetId = (int) $validated['account_id'];
        $lines = $net > 0
            ? [
                ['account_id' => $targetId, 'debit' => $net],
                ['account_id' => $suspenseAccountId, 'credit' => $net],
            ]
            : [
                ['account_id' => $suspenseAccountId, 'debit' => abs($net)],
                ['account_id' => $targetId, 'credit' => abs($net)],
            ];

        $correction = Idempotent::run($request, Journal::class, fn () =>
            DB::transaction(function () use ($journal, $lines, $companyId, $targetId, $net) {
                $j = $this->ledger->post([
                    'company_id' => $companyId,
                    'branch_id' => $journal->branch_id,
                    'entry_date' => now()->toDateString(),
                    'reference_number' => 'Reclass ' . $journal->journal_no,
                    'source_type' => 'suspense_correction',
                    'source_id' => $journal->id,
                    'memo' => 'Reclass suspense from ' . $journal->journal_no . ' to account #' . $targetId,
                    'lines' => $lines,
                ]);

                AuditLog::create([
                    'company_id' => $companyId,
                    'branch_id' => $journal->branch_id ?? session('current_branch_id'),
                    'user_id' => Auth::id(),
                    'module' => 'payment_account',
                    'action' => 'link_suspense',
                    'subject_type' => Journal::class,
                    'subject_id' => $journal->id,
                    'subject_name' => $journal->journal_no,
                    'description' => 'Reclassified ' . number_format(abs($net), 4) . ' from Suspense to account #' . $targetId,
                    'new_values' => ['account_id' => $targetId, 'amount' => abs($net)],
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);

                return $j;
            })
        );

        return response()->json([
            'message' => __('Suspense reclassified and journal posted.'),
            'data' => $correction->load('lines.account:id,account_number,name'),
        ]);
    }

    // ── internals ────────────────────────────────────────────────────────

    /** tender.* mapping → payment account id per method (branch-aware). */
    private function methodDefaultAccounts(int $companyId): array
    {
        $branchId = session('current_branch_id') ? (int) session('current_branch_id') : null;
        $keys = [
            'CASH' => 'tender.cash',
            'BANK_TRANSFER' => 'tender.bank_transfer',
            'CHEQUE' => 'tender.cheque',
            'MOBILE_MONEY' => 'tender.mobile_money',
            'CASH_UNLINKED' => 'tender.cash_unlinked',
        ];

        $mappings = AccountMapping::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('key', $keys)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))
            ->get(['key', 'account_id', 'branch_id']);

        $paymentAccountIds = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_payment_account', true)
            ->where('is_active', true)
            ->pluck('id');

        $defaults = [];
        foreach ($keys as $method => $key) {
            $match = $mappings->where('key', $key)->firstWhere('branch_id', $branchId)
                ?? $mappings->where('key', $key)->firstWhere('branch_id', null);
            $defaults[$method] = $match && $paymentAccountIds->contains($match->account_id)
                ? $match->account_id
                : null;
        }

        return $defaults;
    }

    private function unlinkedRow($payment, string $sourceType, string $label, ?string $docNo, ?string $party, array $defaults, $accountNames): array
    {
        $method = $payment->payment_method ?? '';
        $defaultId = $defaults[$method] ?? null;

        return [
            'kind' => 'payment',
            'source_type' => $sourceType,
            'source_id' => $payment->id,
            'journal_id' => null,
            'type' => $label,
            'payment_no' => $payment->payment_no ?? ('#' . $payment->id),
            'document_no' => $docNo,
            'party' => $party,
            'payment_method' => $method,
            'amount' => (float) $payment->amount,
            'payment_date' => optional($payment->payment_date)->toDateString() ?? $payment->payment_date,
            'branch_id' => $payment->branch_id,
            'branch_name' => $payment->branch?->name,
            'current_account' => $defaultId ? ($accountNames[$defaultId] ?? null) : 'Suspense',
        ];
    }

    /** Human-readable label for an operational source type. */
    private function sourceLabel(string $sourceType): string
    {
        return [
            'pos_sale' => __('POS Sale'),
            'pos_sale_payment' => __('Sale Payment'),
            'sales_return' => __('Sales Return'),
            'goods_received' => __('Goods Received'),
            'purchase_payment' => __('Purchase Payment'),
            'expense' => __('Expense Accrual'),
            'expense_payment' => __('Expense Payment'),
            'stock_adjustment' => __('Stock Adjustment'),
            'payslip_accrual' => __('Payslip Accrual'),
            'payslip_payment' => __('Payslip Payment'),
            'pos_register_movement' => __('Register Movement'),
            'pos_register_variance' => __('Register Variance'),
            'advance_salary' => __('Advance Salary'),
            'journal_reversal' => __('Journal Reversal'),
        ][$sourceType] ?? $sourceType;
    }

    private function paymentAccountRule(int $companyId): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists('acc_accounts', 'id')->where(function ($q) use ($companyId) {
            $q->where('company_id', $companyId)
              ->where('is_payment_account', true)
              ->where('is_active', true)
              ->where('account_sub_type', 'not like', '%_group');
        });
    }

    /**
     * Deposits/withdrawals land as DRAFTS (maker-checker) — money only moves
     * when a second user approves the journal.
     */
    private function post(Request $request, array $validated, string $sourceType, array $lines, string $message, bool $guardBalance = false): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        $account = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail($validated['account_id']);

        // The money's location is the payment account's branch — the draft
        // stamps THAT branch, never whatever the actor happens to be
        // viewing. A branch-tagged account also gates the writer; a
        // company-level account lets the actor's resolved branch through.
        if ($account->branch_id !== null) {
            BranchScope::assertCanAccess((int) $account->branch_id);
            $branchId = (int) $account->branch_id;
        } else {
            $branchId = BranchScope::writableBranchId($request, session('current_branch_id'));
        }
        if (BranchScope::accessibleIds() !== null && $branchId === null) {
            return response()->json(['message' => __('Select a branch before posting :what.', [
                'what' => ['deposit' => __('deposits'), 'withdrawal' => __('withdrawals'), 'transfer' => __('transfers')][$sourceType] ?? $sourceType,
            ])], 422);
        }

        if ($existing = Idempotent::existing(Journal::class, $request)) {
            return response()->json([
                'message' => __(':type already saved as draft — it posts once approved', ['type' => ucfirst($sourceType)]),
                'data' => $existing->load('lines.account:id,account_number,name'),
                'deduplicated' => true,
            ], 200);
        }

        try {
            $journal = Idempotent::run($request, Journal::class, fn () =>
                DB::transaction(function () use ($validated, $sourceType, $lines, $guardBalance, $branchId) {
                    if ($guardBalance) {
                        $this->ledger->assertSufficientBalances($lines, (int) session('current_company_id'));
                    }

                    return $this->ledger->draft([
                        'entry_date' => $validated['entry_date'],
                        'branch_id' => $branchId,
                        'memo' => $validated['memo'] ?? ucfirst($sourceType),
                        'source_type' => $sourceType,
                        'client_request_id' => $validated['client_request_id'] ?? null,
                        'lines' => $lines,
                    ]);
                })
            );
        } catch (InsufficientBalanceException|UnbalancedJournalException|ClosedAccountingPeriodException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        AuditLog::create([
            'company_id' => session('current_company_id'),
            'branch_id' => $account?->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'payment_account',
            'action' => $sourceType,
            'subject_type' => 'Account',
            'subject_id' => $account?->id,
            'subject_name' => $account?->name,
            'description' => ucfirst($sourceType) . ' of ' . $validated['amount'] . ' on ' . ($account?->name ?? 'account'),
            'new_values' => $validated,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return response()->json([
            'message' => $message,
            'data' => $journal->load('lines.account:id,account_number,name'),
        ], 201);
    }
}
