<?php

namespace Modules\Accounting\Console\Commands;

use Modules\Accounting\Models\Journal;
use App\Models\HRMbot\Payslip;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpensePayment;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SalesReturn;
use App\Models\POSbot\StockAdjustmentHeader;
use Modules\Accounting\Services\PostingService;
use Illuminate\Console\Command;

/**
 * Replay historical operational documents through PostingService so the
 * ledger reflects pre-go-live activity. Safe to re-run: sources that already
 * have a posted journal are skipped (no reversal noise, no double posting).
 *
 * Sale payments are classified before sales post: a payment recorded within
 * a few minutes of its sale's creation is treated as "inline" and is carried
 * inside the sale journal; later payments get their own journal — matching
 * the real-time hook behaviour.
 */
class AccountingBackfillCommand extends Command
{
    protected $signature = 'accounting:backfill
        {--from= : Only documents dated on/after this date (Y-m-d)}
        {--to= : Only documents dated on/before this date (Y-m-d)}
        {--company= : Limit to a single company id}
        {--dry-run : Count what would post without writing journals}';

    protected $description = 'Backfill accounting journals from historical sales, payments, returns, purchases, expenses, adjustments and payroll';

    private const INLINE_PAYMENT_WINDOW_SECONDS = 300;

    private int $posted = 0;

    private int $skipped = 0;

    public function handle(PostingService $posting): int
    {
        $from = $this->option('from');
        $to = $this->option('to');
        $companyId = $this->option('company') ? (int) $this->option('company') : null;
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn(__('Dry run — no journals will be written.'));
        }

        // Step 1: standalone sale payments (recorded after the sale) post
        // their own journals first, so postSale() excludes them from the
        // sale journal's tender debits and carries them via AR instead.
        $this->step('Sale payments (standalone)', function () use ($from, $to, $companyId, $dryRun, $posting) {
            SalePayment::withoutGlobalScopes()
                ->whereHas('sale', fn ($q) => $q->withoutGlobalScopes()->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES))
                ->with('sale:id,created_at')
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->when($from, fn ($q) => $q->whereDate('payment_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('payment_date', '<=', $to))
                ->chunkById(200, function ($payments) use ($dryRun, $posting) {
                    foreach ($payments as $payment) {
                        $isInline = $payment->sale
                            && $payment->created_at->diffInSeconds($payment->sale->created_at) <= self::INLINE_PAYMENT_WINDOW_SECONDS;
                        if ($isInline) {
                            continue;
                        }
                        $this->post($posting, 'pos_sale_payment', $payment, $dryRun, fn () => $posting->postSalePayment($payment));
                    }
                });
        });

        // Step 2: completed sales (inline payments ride inside the sale journal)
        $this->step('Completed sales', function () use ($from, $to, $companyId, $dryRun, $posting) {
            Sale::withoutGlobalScopes()
                ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->when($from, fn ($q) => $q->whereDate('sale_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('sale_date', '<=', $to))
                ->chunkById(200, function ($sales) use ($dryRun, $posting) {
                    foreach ($sales as $sale) {
                        $this->post($posting, 'pos_sale', $sale, $dryRun, fn () => $posting->postSale($sale));
                    }
                });
        });

        // Step 3: completed sales returns
        $this->step('Sales returns', function () use ($from, $to, $companyId, $dryRun, $posting) {
            SalesReturn::withoutGlobalScopes()
                ->where('status', 'COMPLETED')
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->when($from, fn ($q) => $q->whereDate('return_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('return_date', '<=', $to))
                ->chunkById(200, function ($returns) use ($dryRun, $posting) {
                    foreach ($returns as $return) {
                        $this->post($posting, 'sales_return', $return, $dryRun, fn () => $posting->postSalesReturn($return));
                    }
                });
        });

        // Step 4: goods received + supplier payments
        $this->step('Goods received notes', function () use ($from, $to, $companyId, $dryRun, $posting) {
            GoodsReceivedNote::withoutGlobalScopes()
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->when($from, fn ($q) => $q->whereDate('received_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('received_date', '<=', $to))
                ->chunkById(200, function ($grns) use ($dryRun, $posting) {
                    foreach ($grns as $grn) {
                        $this->post($posting, 'goods_received', $grn, $dryRun, fn () => $posting->postGoodsReceived($grn));
                    }
                });
        });

        $this->step('Purchase payments', function () use ($from, $to, $companyId, $dryRun, $posting) {
            PurchasePayment::withoutGlobalScopes()
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->when($from, fn ($q) => $q->whereDate('payment_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('payment_date', '<=', $to))
                ->chunkById(200, function ($payments) use ($dryRun, $posting) {
                    foreach ($payments as $payment) {
                        $this->post($posting, 'purchase_payment', $payment, $dryRun, fn () => $posting->postPurchasePayment($payment));
                    }
                });
        });

        // Step 5: approved expenses + their payments
        $this->step('Expense accruals', function () use ($from, $to, $companyId, $dryRun, $posting) {
            Expense::withoutGlobalScopes()
                ->where('status', 'APPROVED')
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->when($from, fn ($q) => $q->whereDate('expense_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('expense_date', '<=', $to))
                ->chunkById(200, function ($expenses) use ($dryRun, $posting) {
                    foreach ($expenses as $expense) {
                        $this->post($posting, 'expense', $expense, $dryRun, fn () => $posting->postExpenseAccrual($expense));
                    }
                });
        });

        $this->step('Expense payments', function () use ($from, $to, $companyId, $dryRun, $posting) {
            ExpensePayment::withoutGlobalScopes()
                ->whereHas('expense', fn ($q) => $q->withoutGlobalScopes()->whereNotIn('status', ['REJECTED', 'CANCELLED']))
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->when($from, fn ($q) => $q->whereDate('payment_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('payment_date', '<=', $to))
                ->chunkById(200, function ($payments) use ($dryRun, $posting) {
                    foreach ($payments as $payment) {
                        $this->post($posting, 'expense_payment', $payment, $dryRun, fn () => $posting->postExpensePayment($payment));
                    }
                });
        });

        // Step 6: posted stock adjustments
        $this->step('Stock adjustments', function () use ($from, $to, $companyId, $dryRun, $posting) {
            StockAdjustmentHeader::withoutGlobalScopes()
                ->where('status', 'posted')
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->when($from, fn ($q) => $q->whereDate('adjustment_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('adjustment_date', '<=', $to))
                ->chunkById(200, function ($headers) use ($dryRun, $posting) {
                    foreach ($headers as $header) {
                        $this->post($posting, 'stock_adjustment', $header, $dryRun, fn () => $posting->postStockAdjustment($header));
                    }
                });
        });

        // Step 7: approved/paid payslips (accrual + payment)
        $this->step('Payslip accruals & payments', function () use ($from, $to, $companyId, $dryRun, $posting) {
            Payslip::withoutGlobalScopes()
                ->whereIn('status', ['approved', 'paid'])
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->when($from, fn ($q) => $q->whereDate('pay_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('pay_date', '<=', $to))
                ->chunkById(200, function ($payslips) use ($dryRun, $posting) {
                    foreach ($payslips as $payslip) {
                        $this->post($posting, 'payslip_accrual', $payslip, $dryRun, fn () => $posting->postPayslipAccrual($payslip));
                        if ($payslip->status === 'paid') {
                            $this->post($posting, 'payslip_payment', $payslip, $dryRun, fn () => $posting->postPayslipPayment($payslip));
                        }
                    }
                });
        });

        // Step 8: register pay-in/pay-out movements + closing variances
        $this->step('Register movements', function () use ($companyId, $dryRun, $posting) {
            \App\Models\POSbot\PosRegisterMovement::withoutGlobalScopes()
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->chunkById(200, function ($movements) use ($dryRun, $posting) {
                    foreach ($movements as $movement) {
                        $this->post($posting, 'pos_register_movement', $movement, $dryRun, fn () => $posting->postRegisterMovement($movement));
                    }
                });
        });

        $this->step('Register variances', function () use ($companyId, $dryRun, $posting) {
            \App\Models\POSbot\PosRegister::withoutGlobalScopes()
                ->where('status', 'CLOSED')
                ->whereRaw('ABS(variance) > 0.0001')
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->chunkById(200, function ($registers) use ($dryRun, $posting) {
                    foreach ($registers as $register) {
                        $this->post($posting, 'pos_register_variance', $register, $dryRun, fn () => $posting->postRegisterVariance($register));
                    }
                });
        });

        // Step 9: approved advance salary disbursements
        $this->step('Advance salary', function () use ($companyId, $dryRun, $posting) {
            \App\Models\HRMbot\AdvanceSalaryRequest::withoutGlobalScopes()
                ->where('status', 'approved')
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->chunkById(200, function ($advances) use ($dryRun, $posting) {
                    foreach ($advances as $advance) {
                        $this->post($posting, 'advance_salary', $advance, $dryRun, fn () => $posting->postAdvanceSalaryDisbursement($advance));
                    }
                });
        });

        $this->newLine();
        $this->info(__('Done — :posted journal(s) :verb, :skipped skipped (already posted).', [
            'posted' => $this->posted,
            'verb' => $dryRun ? __('would post') : __('posted'),
            'skipped' => $this->skipped,
        ]));

        return self::SUCCESS;
    }

    private function step(string $label, callable $run): void
    {
        $this->info(__('→ :label...', ['label' => $label]));
        $run();
    }

    /**
     * Skip sources that already carry a posted journal so re-runs are clean;
     * a null return from the poster (zero amount / logged failure) counts as
     * skipped rather than posted.
     */
    private function post(PostingService $posting, string $sourceType, object $source, bool $dryRun, callable $fn): void
    {
        if ($this->alreadyPosted($sourceType, (int) $source->id, (int) $source->company_id)) {
            $this->skipped++;

            return;
        }

        if ($dryRun) {
            $this->posted++;

            return;
        }

        $fn() ? $this->posted++ : $this->skipped++;
    }

    private function alreadyPosted(string $sourceType, int $sourceId, int $companyId): bool
    {
        return Journal::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('status', 'posted')
            ->exists();
    }
}
