<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\PostingFailure;
use App\Models\HRMbot\AdvanceSalaryRequest;
use App\Models\HRMbot\Payslip;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpensePayment;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PosRegisterMovement;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SalesReturn;
use App\Models\POSbot\StockAdjustmentHeader;
use Modules\Accounting\Services\PostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Financial integrity monitor — surfaces operational records that should
 * have produced a ledger journal but didn't (posting failures swallowed by
 * PostingService::safely, closed periods), plus journals whose lines were
 * routed to the Suspense account because a mapping key was unmapped.
 *
 * Every flagged row can be retried via repost(): LedgerService::post() is
 * idempotent on source_type+source_id so retries never double-post.
 */
class AccountingIntegrityController extends Controller
{
    /** Sale payments recorded within this window of the sale are "inline" —
     *  carried inside the sale journal, no separate journal expected. */
    private const INLINE_PAYMENT_WINDOW_SECONDS = 300;

    private const SCAN_LIMIT = 1000;
    private const ISSUE_LIMIT = 200;

    /**
     * GET api/accounting/integrity/unposted
     * Operational records with no posted journal + suspense-routed lines.
     */
    public function unposted(\Modules\Accounting\Services\LedgerService $ledger): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        $issues = [];

        foreach ($this->sources($companyId) as $sourceType => $spec) {
            \App\Support\BranchScope::constrain($spec['query'], $spec['branch_col'] ?? 'branch_id');

            // A monitoring screen that 500s on one bad source hides every
            // other gap — a source whose scan itself fails is surfaced as
            // its own issue row instead.
            try {
                $rows = $spec['query']->limit(self::SCAN_LIMIT)->get();
            } catch (\Throwable $e) {
                $issues[] = [
                    'source_type' => $sourceType,
                    'source_id' => 0,
                    'label' => $spec['label'],
                    'reference' => '—',
                    'branch_id' => null,
                    'amount' => null,
                    'date' => now()->toDateTimeString(),
                    'state' => 'scan_error',
                    'posting_error' => 'Integrity scan failed: ' . $e->getMessage(),
                ];
                continue;
            }

            if ($sourceType === 'pos_sale_payment') {
                $rows = $rows->filter(fn ($r) =>
                    strtotime((string) $r->pay_created_at) - strtotime((string) $r->sale_created_at)
                        > self::INLINE_PAYMENT_WINDOW_SECONDS
                );
            }

            if ($rows->isEmpty()) {
                continue;
            }

            $postedIds = Journal::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('source_type', $sourceType)
                ->where('status', 'posted')
                ->whereIn('source_id', $rows->pluck('id'))
                ->pluck('source_id')
                ->all();

            foreach ($rows->whereNotIn('id', $postedIds)->take(self::ISSUE_LIMIT) as $row) {
                $ref = $row->ref
                    ?? trim(($row->register_no ?? '') . ' ' . ($row->movement_type ?? ''))
                    ?: ($sourceType === 'advance_salary' ? 'ADV-' . $row->id : (string) $row->id);

                $issues[] = [
                    'source_type' => $sourceType,
                    'source_id' => $row->id,
                    'label' => $spec['label'],
                    'reference' => $ref,
                    'branch_id' => $row->branch_id,
                    'amount' => $row->amount !== null ? (float) $row->amount : null,
                    'date' => $row->doc_date,
                    'state' => 'unposted',
                ];
            }
        }

        usort($issues, fn ($a, $b) => strcmp((string) $b['date'], (string) $a['date']));

        // Attach the durable posting-failure flags so each issue explains
        // itself (closed period, missing suspense account, etc.) instead of
        // just "no journal found". Flags for already-healed sources are
        // cleared on the successful post path; flags whose source was
        // deleted are cleared by voidSource.
        $failures = PostingFailure::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->get(['source_type', 'source_id', 'error', 'updated_at'])
            ->keyBy(fn ($f) => $f->source_type . ':' . $f->source_id);

        foreach ($issues as &$issue) {
            $flag = $failures->get($issue['source_type'] . ':' . $issue['source_id']);
            if ($flag) {
                $issue['posting_error'] = $flag->error;
                $issue['failed_at'] = $flag->updated_at;
            }
        }
        unset($issue);

        $suspense = $this->suspenseIssues($companyId);

        // Denormalized balances must tie out to posted lines; any drift is
        // a report-corrupting bug, surfaced next to the other gaps.
        $drift = $ledger->verifyBalances($companyId);

        return response()->json([
            'data' => [
                'unposted' => $issues,
                'suspense' => $suspense,
                'balance_drift' => $drift,
                'unposted_count' => count($issues),
                'suspense_count' => count($suspense),
                'balance_drift_count' => count($drift),
                'posting_failure_count' => $failures->count(),
            ],
        ]);
    }

    /**
     * POST api/accounting/integrity/repost {source_type, source_id}
     * Re-runs the posting for a flagged record. Idempotent.
     */
    public function repost(Request $request, PostingService $posting): JsonResponse
    {
        $validated = $request->validate([
            'source_type' => ['required', 'string', 'max:100'],
            'source_id' => ['required', 'integer', 'min:1'],
        ]);

        $sourceType = $validated['source_type'];
        $sourceId = (int) $validated['source_id'];

        $posters = [
            'pos_sale' => [Sale::class, 'postSale'],
            'pos_sale_payment' => [SalePayment::class, 'postSalePayment'],
            'sales_return' => [SalesReturn::class, 'postSalesReturn'],
            'goods_received' => [GoodsReceivedNote::class, 'postGoodsReceived'],
            'purchase_payment' => [PurchasePayment::class, 'postPurchasePayment'],
            'expense' => [Expense::class, 'postExpenseAccrual'],
            'expense_payment' => [ExpensePayment::class, 'postExpensePayment'],
            'stock_adjustment' => [StockAdjustmentHeader::class, 'postStockAdjustment'],
            'payslip_accrual' => [Payslip::class, 'postPayslipAccrual'],
            'payslip_payment' => [Payslip::class, 'postPayslipPayment'],
            'pos_register_movement' => [PosRegisterMovement::class, 'postRegisterMovement'],
            'pos_register_variance' => [PosRegister::class, 'postRegisterVariance'],
            'advance_salary' => [AdvanceSalaryRequest::class, 'postAdvanceSalaryDisbursement'],
        ];

        abort_unless(isset($posters[$sourceType]), 422, 'Unknown source type.');
        [$modelClass, $method] = $posters[$sourceType];

        // Tenant boundary applies to everyone — unrestricted users included.
        // Foreign company ids resolve as 404 rather than leaking existence.
        $record = $modelClass::withoutGlobalScopes()
            ->where('company_id', \App\Support\BranchScope::companyId())
            ->findOrFail($sourceId);

        // Branch-restricted users may only repost records in their branches;
        // a NULL branch fails the membership check (fail-closed).
        $accessible = \App\Support\BranchScope::accessibleIds();
        abort_if(
            $accessible !== null && ! in_array((int) $record->branch_id, $accessible, true),
            403,
            'You do not have access to this record.'
        );

        $journal = $posting->{$method}($record);

        if (!$journal) {
            return response()->json([
                'message' => __('Posting failed — check the log for details (closed period, missing suspense account, or zero amount).'),
            ], 422);
        }

        return response()->json([
            'message' => __('Journal posted.'),
            'data' => $journal->load('lines'),
        ]);
    }

    /**
     * Operational sources that must carry a posted journal.
     *
     * @return array<string, array{label: string, query: \Illuminate\Database\Eloquent\Builder}>
     */
    private function sources(int $companyId): array
    {
        return [
            'pos_sale' => [
                'label' => __('POS Sale'),
                'query' => Sale::withoutGlobalScopes()->where('company_id', $companyId)
                    ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                    ->select(['id', 'company_id', 'branch_id', 'invoice_no as ref', 'grand_total as amount', 'sale_date as doc_date']),
            ],
            'pos_sale_payment' => [
                'label' => __('Sale Payment'),
                'branch_col' => 'sale_payments.branch_id',
                'query' => SalePayment::withoutGlobalScopes()->where('sale_payments.company_id', $companyId)
                    ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
                    ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                    ->select(['sale_payments.id', 'sale_payments.company_id', 'sale_payments.branch_id', 'sale_payments.payment_no as ref', 'sale_payments.amount', 'sale_payments.payment_date as doc_date', 'sale_payments.created_at as pay_created_at', 'sales.created_at as sale_created_at']),
            ],
            'sales_return' => [
                'label' => __('Sales Return'),
                'query' => SalesReturn::withoutGlobalScopes()->where('company_id', $companyId)
                    ->where('status', 'COMPLETED')
                    ->select(['id', 'company_id', 'branch_id', 'return_number as ref', 'return_total as amount', 'return_date as doc_date']),
            ],
            'goods_received' => [
                'label' => __('Goods Received'),
                // Zero-value GRNs post nothing — postGoodsReceived returns null.
                'query' => GoodsReceivedNote::withoutGlobalScopes()->where('company_id', $companyId)
                    ->where('total_net_amount', '>', 0.0001)
                    ->select(['id', 'company_id', 'branch_id', 'grn_number as ref', 'total_net_amount as amount', 'received_date as doc_date']),
            ],
            'purchase_payment' => [
                'label' => __('Purchase Payment'),
                'query' => PurchasePayment::withoutGlobalScopes()->where('company_id', $companyId)
                    ->select(['id', 'company_id', 'branch_id', 'payment_no as ref', 'amount', 'payment_date as doc_date']),
            ],
            'expense' => [
                'label' => __('Expense Accrual'),
                // Zero-amount expenses post nothing — postExpenseAccrual returns null.
                'query' => Expense::withoutGlobalScopes()->where('company_id', $companyId)
                    ->where('status', 'APPROVED')
                    ->where('amount', '>', 0.0001)
                    ->select(['id', 'company_id', 'branch_id', 'expense_number as ref', 'amount', 'expense_date as doc_date']),
            ],
            'expense_payment' => [
                'label' => __('Expense Payment'),
                'branch_col' => 'expense_payments.branch_id',
                'query' => ExpensePayment::withoutGlobalScopes()->where('expense_payments.company_id', $companyId)
                    ->join('expenses', 'expenses.id', '=', 'expense_payments.expense_id')
                    ->whereNotIn('expenses.status', ['REJECTED', 'CANCELLED'])
                    ->select(['expense_payments.id', 'expense_payments.company_id', 'expense_payments.branch_id', 'expense_payments.payment_no as ref', 'expense_payments.amount', 'expense_payments.payment_date as doc_date']),
            ],
            'stock_adjustment' => [
                'label' => __('Stock Adjustment'),
                'query' => StockAdjustmentHeader::withoutGlobalScopes()->where('company_id', $companyId)
                    ->where('status', 'posted')
                    ->select(['id', 'company_id', 'branch_id', 'reference_no as ref', DB::raw('NULL as amount'), 'adjustment_date as doc_date']),
            ],
            'payslip_accrual' => [
                'label' => __('Payslip Accrual'),
                // Zero-gross slips (both legs) produce no journal by design —
                // postPayslipAccrual returns null, so flagging them is noise.
                'query' => Payslip::withoutGlobalScopes()->where('company_id', $companyId)
                    ->whereIn('status', ['approved', 'paid'])
                    ->where(function ($q) {
                        $q->where('gross_pay', '>', 0.0001)
                            ->orWhere('gross_pay_2', '>', 0.0001);
                    })
                    ->select(['id', 'company_id', 'branch_id', 'payslip_number as ref', 'gross_pay as amount', 'pay_date as doc_date']),
            ],
            'payslip_payment' => [
                'label' => __('Payslip Payment'),
                // A payment journal exists only when there is net pay in
                // either leg or an advance-salary recovery to book —
                // fully-deducted slips legitimately produce none.
                'query' => Payslip::withoutGlobalScopes()->where('company_id', $companyId)
                    ->where('status', 'paid')
                    ->where(function ($q) use ($companyId) {
                        $q->where('net_pay', '>', 0.0001)
                            ->orWhere('net_pay_2', '>', 0.0001)
                            ->orWhereExists(function ($sub) use ($companyId) {
                                $sub->select(DB::raw(1))
                                    ->from('payslip_items')
                                    ->whereColumn('payslip_items.payslip_id', 'payslips.id')
                                    ->where('payslip_items.type', 'deduction')
                                    ->whereIn('payslip_items.name', function ($names) use ($companyId) {
                                        $names->select('name')->from('deductions')
                                            ->where('company_id', $companyId)
                                            ->where('code', 'ADVANCE_SALARY');
                                    });
                            });
                    })
                    ->select(['id', 'company_id', 'branch_id', 'payslip_number as ref', 'net_pay as amount', 'pay_date as doc_date']),
            ],
            'pos_register_movement' => [
                'label' => __('Register Movement'),
                'branch_col' => 'pos_register_movements.branch_id',
                'query' => PosRegisterMovement::withoutGlobalScopes()->where('pos_register_movements.company_id', $companyId)
                    ->join('pos_registers', 'pos_registers.id', '=', 'pos_register_movements.register_id')
                    ->select(['pos_register_movements.id', 'pos_register_movements.company_id', 'pos_register_movements.branch_id', 'pos_registers.register_no', 'pos_register_movements.type as movement_type', 'pos_register_movements.amount', 'pos_register_movements.created_at as doc_date']),
            ],
            'pos_register_variance' => [
                'label' => __('Register Variance'),
                'query' => PosRegister::withoutGlobalScopes()->where('company_id', $companyId)
                    ->where('status', 'CLOSED')
                    ->whereRaw('ABS(variance) > 0.0001')
                    ->select(['id', 'company_id', 'branch_id', 'register_no as ref', DB::raw('ABS(variance) as amount'), 'closed_at as doc_date']),
            ],
            'advance_salary' => [
                'label' => __('Advance Salary'),
                'query' => AdvanceSalaryRequest::withoutGlobalScopes()->where('company_id', $companyId)
                    ->where('status', 'approved')
                    ->select(['id', 'company_id', 'branch_id', 'amount', 'processed_at as doc_date']),
            ],
        ];
    }

    /**
     * Posted journals that touched the company Suspense account — an
     * unmapped account_key landed here instead of its intended account.
     */
    private function suspenseIssues(int $companyId): array
    {
        $journalIds = DB::table('acc_journal_lines')
            ->join('acc_journals', 'acc_journals.id', '=', 'acc_journal_lines.journal_id')
            ->join('acc_accounts', 'acc_accounts.id', '=', 'acc_journal_lines.account_id')
            ->where('acc_journals.company_id', $companyId)
            ->where('acc_journals.status', 'posted')
            ->where('acc_accounts.account_sub_type', 'suspense')
            ->whereNotNull('acc_journals.source_type')
            ->distinct()
            ->limit(self::SCAN_LIMIT)
            ->pluck('acc_journal_lines.journal_id');

        if ($journalIds->isEmpty()) {
            return [];
        }

        $labels = collect($this->sources($companyId))->map(fn ($s) => $s['label']);

        $query = Journal::withoutGlobalScopes()
            ->whereIn('id', $journalIds)
            ->with(['lines.account']);
        \App\Support\BranchScope::constrain($query, 'acc_journals.branch_id');

        return $query
            ->orderByDesc('entry_date')
            ->limit(self::ISSUE_LIMIT)
            ->get()
            ->map(function ($j) use ($labels) {
                $suspenseAmount = $j->lines
                    ->filter(fn ($l) => $l->account?->account_sub_type === 'suspense')
                    ->sum(fn ($l) => (float) $l->debit + (float) $l->credit);

                return [
                    'journal_id' => $j->id,
                    'journal_no' => $j->journal_no,
                    'source_type' => $j->source_type,
                    'source_id' => $j->source_id,
                    'label' => $labels[$j->source_type] ?? $j->source_type,
                    'reference' => $j->reference_number,
                    'branch_id' => $j->branch_id,
                    'amount' => round($suspenseAmount, 4),
                    'date' => $j->entry_date,
                    'state' => 'suspense',
                ];
            })
            ->values()
            ->all();
    }
}
