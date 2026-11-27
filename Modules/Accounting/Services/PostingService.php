<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\PostingFailure;
use App\Models\HRMbot\AdvanceSalaryRequest;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Payslip;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpensePayment;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PosRegisterMovement;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SaleRefund;
use App\Models\POSbot\SalesReturn;
use App\Models\POSbot\StockAdjustmentHeader;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Accounting\Notifications\AccountingPostingFailedNotification;

/**
 * Translates operational events (sales, GRNs, payments, expenses, payroll,
 * stock adjustments) into balanced journal entries via LedgerService.
 *
 * Posting failures are non-blocking by default: the error is recorded in
 * acc_posting_failures (and the audit log) inside the caller's transaction,
 * then null is returned so the operation still commits — the gap is durable
 * state, visible on the integrity screen and healed by repost/backfill.
 * Set ACCOUNTING_REQUIRED=true to invert that: a posting failure then throws
 * and rolls the whole operation back.
 * Unmapped account keys already fall back to the Suspense account inside
 * LedgerService, so postings always land somewhere auditable.
 */
class PostingService
{
    public function __construct(private LedgerService $ledger) {}

    // ── POS sales ────────────────────────────────────────────────────────

    /**
     * Post (or repost, if edited) the journal for a COMPLETED sale:
     *   Dr tender(s) per payment method / Dr AR for balance due
     *   Cr Sales Revenue (net of tax) / Cr Tax Payable
     *   Dr COGS / Cr Inventory (at item unit_cost)
     */
    public function postSale(Sale $sale): ?Journal
    {
        return $this->safely(function () use ($sale) {
            $sale->loadMissing(['payments', 'items']);

            $tax = round((float) $sale->tax_total + (float) $sale->order_tax_amount, 4);
            $grandTotal = (float) $sale->grand_total;
            // EVERY discount bucket is debited to contra-revenue so the
            // ledger shows gross revenue less discounts — the net revenue
            // credit is unchanged. discount_total holds manual + line
            // promos only; order-level promo allocations are the remainder
            // of promotions_discount_amount, and loyalty redemptions have
            // their own sale column.
            $loyaltyDiscount = round((float) ($sale->loyalty_discount_amount ?? 0), 4);
            $orderPromoDiscount = max(0.0, round(
                (float) ($sale->promotions_discount_amount ?? 0)
                    - $sale->items->sum(fn ($i) => (float) ($i->promotion_discount_amount ?? 0)),
                4
            ));
            $discounts = round(
                (float) $sale->discount_total
                    + (float) $sale->invoice_discount_amount
                    + $orderPromoDiscount
                    + $loyaltyDiscount,
                4
            );
            $revenue = round($grandTotal - $tax + $discounts, 4);
            $cogs = round($sale->items->sum(fn ($i) => (float) $i->quantity * (float) $i->unit_cost), 4);

            // Payments recorded later via the payments endpoint post their own
            // 'pos_sale_payment' journals — exclude them here so a sale repost
            // never double-counts tender debits.
            $externallyPostedIds = Journal::withoutGlobalScopes()
                ->where('company_id', $sale->company_id)
                ->where('source_type', 'pos_sale_payment')
                ->whereIn('source_id', $sale->payments->pluck('id'))
                ->where('status', 'posted')
                ->pluck('source_id');

            $lines = [];
            $inlinePaid = 0.0;

            foreach ($sale->payments as $payment) {
                if ((float) $payment->amount <= 0 || $externallyPostedIds->contains($payment->id)) {
                    continue;
                }
                $inlinePaid += (float) $payment->amount;
                $lines[] = self::tenderLine($payment, (float) $payment->amount, 'debit')
                    + ['memo' => 'Payment ' . $payment->payment_no];
            }

            // AR covers what the sale journal itself leaves unpaid; external
            // payment journals draw AR down separately.
            $this->push($lines, 'sale.receivable', round($grandTotal - $inlinePaid, 4), 'debit');

            if ($loyaltyDiscount > 0.0001 && class_exists(\Modules\LoyaltyPromotions\Services\LoyaltyAccountingBridge::class)) {
                $loyaltyKey = \Modules\LoyaltyPromotions\Services\LoyaltyAccountingBridge::resolveLoyaltyAccountKey($sale->company_id);
                $ordinaryDiscounts = max(0.0, round($discounts - $loyaltyDiscount, 4));
                $this->push($lines, $loyaltyKey, $loyaltyDiscount, 'debit');
                $this->push($lines, 'sale.discounts', $ordinaryDiscounts, 'debit');
            } else {
                $this->push($lines, 'sale.discounts', $discounts, 'debit');
            }

            $this->push($lines, 'sale.revenue', $revenue, 'credit');
            $this->push($lines, 'sale.tax_payable', $tax, 'credit');

            if ($cogs > 0.0001) {
                $this->push($lines, 'sale.cogs', $cogs, 'debit');
                $this->push($lines, 'sale.inventory', $cogs, 'credit');
            }

            return $this->ledger->repost([
                'company_id' => $sale->company_id,
                'branch_id' => $sale->branch_id,
                'entry_date' => optional($sale->sale_date)->toDateString() ?? now()->toDateString(),
                'reference_number' => $sale->invoice_no,
                'source_type' => 'pos_sale',
                'source_id' => $sale->id,
                'memo' => 'POS sale ' . $sale->invoice_no,
                'lines' => $lines,
            ]);
        }, 'pos_sale', $sale->id, $sale->company_id);
    }

    /** Dr tender / Cr Accounts Receivable for a follow-up payment on a sale. */
    public function postSalePayment(SalePayment $payment): ?Journal
    {
        return $this->safely(function () use ($payment) {
            return $this->ledger->repost([
                'company_id' => $payment->company_id,
                'branch_id' => $payment->branch_id,
                'entry_date' => optional($payment->payment_date)->toDateString() ?? now()->toDateString(),
                'reference_number' => $payment->payment_no,
                'source_type' => 'pos_sale_payment',
                'source_id' => $payment->id,
                'memo' => 'Sale payment ' . $payment->payment_no,
                'lines' => [
                    self::tenderLine($payment, (float) $payment->amount, 'debit'),
                    ['account_key' => 'sale.receivable', 'credit' => (float) $payment->amount],
                ],
            ]);
        }, 'pos_sale_payment', $payment->id, $payment->company_id);
    }

    /**
     * Post a sales return:
     *   Dr Sales Returns (net) / Dr Tax Payable (tax reversal)
     *   Cr AR (amount applied against due) / Cr tender (cash refunded)
     *   Dr Inventory / Cr COGS for resalable stock, Dr Inventory Adjustments
     *   / Cr COGS for stock written off (damaged/defective).
     */
    public function postSalesReturn(SalesReturn $return): ?Journal
    {
        return $this->safely(function () use ($return) {
            $return->loadMissing(['items', 'refund']);

            $netRevenue = (float) $return->net_subtotal;
            $tax = (float) $return->tax_total;
            $refund = (float) $return->refund_amount;
            $arCredit = round((float) $return->return_total - $refund, 4);

            $resalableCost = round($return->items
                ->where('return_condition', 'RESALABLE')
                ->sum(fn ($i) => (float) $i->quantity * (float) $i->unit_cost), 4);
            $writtenOffCost = round($return->items
                ->reject(fn ($i) => $i->return_condition === 'RESALABLE')
                ->sum(fn ($i) => (float) $i->quantity * (float) $i->unit_cost), 4);

            $lines = [];
            $this->push($lines, 'sale.returns', $netRevenue, 'debit');
            $this->push($lines, 'sale.tax_payable', $tax, 'debit');
            $this->push($lines, 'sale.receivable', $arCredit, 'credit');
            if ($refund > 0.0001) {
                // A PENDING refund has not paid out yet — park the credit in
                // Refunds Payable; markPaid moves it to the real tender
                // account via postSaleRefundSettlement. PAID refunds (cash,
                // store credit) credit tender directly.
                if ($return->refund && $return->refund->status === 'PENDING') {
                    $this->push($lines, 'sale.refunds_payable', $refund, 'credit');
                } else {
                    $lines[] = self::tenderLine($return, $refund, 'credit', 'refund_method');
                }
            }

            if ($resalableCost > 0.0001) {
                $this->push($lines, 'sale.inventory', $resalableCost, 'debit');
                $this->push($lines, 'sale.cogs', $resalableCost, 'credit');
            }
            if ($writtenOffCost > 0.0001) {
                $this->push($lines, 'inventory.adjustment', $writtenOffCost, 'debit');
                $this->push($lines, 'sale.cogs', $writtenOffCost, 'credit');
            }

            return $this->ledger->repost([
                'company_id' => $return->company_id,
                'branch_id' => $return->branch_id,
                'entry_date' => optional($return->return_date)->toDateString() ?? now()->toDateString(),
                'reference_number' => $return->return_number,
                'source_type' => 'sales_return',
                'source_id' => $return->id,
                'memo' => 'Sales return ' . $return->return_number,
                'lines' => $lines,
            ]);
        }, 'sales_return', $return->id, $return->company_id);
    }

    /**
     * Settle a previously PENDING refund — the money actually leaves now:
     *   Dr Refunds Payable / Cr tender (payment account or tender.* map).
     */
    public function postSaleRefundSettlement(SaleRefund $refund): ?Journal
    {
        return $this->safely(function () use ($refund) {
            $amount = round((float) $refund->amount, 4);
            if ($amount <= 0.0001) {
                return null;
            }

            return $this->ledger->repost([
                'company_id' => $refund->company_id,
                'branch_id' => $refund->branch_id,
                'entry_date' => optional($refund->refund_date)->toDateString() ?? now()->toDateString(),
                'reference_number' => $refund->refund_no,
                'source_type' => 'sale_refund',
                'source_id' => $refund->id,
                'memo' => 'Refund payout ' . $refund->refund_no,
                'lines' => [
                    ['account_key' => 'sale.refunds_payable', 'debit' => $amount],
                    self::tenderLine($refund, $amount, 'credit', 'payment_method'),
                ],
            ]);
        }, 'sale_refund', $refund->id, $refund->company_id);
    }

    // ── Purchasing ───────────────────────────────────────────────────────

    /** Dr Inventory / Cr Accounts Payable for goods received against a PO. */
    public function postGoodsReceived(GoodsReceivedNote $grn): ?Journal
    {
        return $this->safely(function () use ($grn) {
            $amount = round((float) $grn->total_net_amount, 4);
            if ($amount <= 0.0001) {
                return null;
            }

            return $this->ledger->repost([
                'company_id' => $grn->company_id,
                'branch_id' => $grn->branch_id,
                'entry_date' => optional($grn->received_date)->toDateString() ?? now()->toDateString(),
                'reference_number' => $grn->grn_number,
                'source_type' => 'goods_received',
                'source_id' => $grn->id,
                'memo' => 'Goods received ' . $grn->grn_number,
                'lines' => [
                    ['account_key' => 'purchase.inventory', 'debit' => $amount],
                    ['account_key' => 'purchase.payable', 'credit' => $amount],
                ],
            ]);
        }, 'goods_received', $grn->id, $grn->company_id);
    }

    /** Dr Accounts Payable / Cr tender for a supplier payment. */
    public function postPurchasePayment(PurchasePayment $payment): ?Journal
    {
        return $this->safely(function () use ($payment) {
            return $this->ledger->repost([
                'company_id' => $payment->company_id,
                'branch_id' => $payment->branch_id,
                'entry_date' => optional($payment->payment_date)->toDateString() ?? now()->toDateString(),
                'reference_number' => $payment->payment_no,
                'source_type' => 'purchase_payment',
                'source_id' => $payment->id,
                'memo' => 'Purchase payment ' . $payment->payment_no,
                'lines' => [
                    ['account_key' => 'purchase.payable', 'debit' => (float) $payment->amount],
                    self::tenderLine($payment, (float) $payment->amount, 'credit'),
                ],
            ]);
        }, 'purchase_payment', $payment->id, $payment->company_id);
    }

    // ── Expenses ─────────────────────────────────────────────────────────

    /** Dr Operating Expense / Cr Expense Payable when an expense is approved. */
    public function postExpenseAccrual(Expense $expense): ?Journal
    {
        return $this->safely(function () use ($expense) {
            $amount = round((float) $expense->amount, 4);
            if ($amount <= 0.0001) {
                return null;
            }

            return $this->ledger->repost([
                'company_id' => $expense->company_id,
                'branch_id' => $expense->branch_id,
                'entry_date' => optional($expense->expense_date)->toDateString() ?? now()->toDateString(),
                'reference_number' => $expense->expense_number,
                'source_type' => 'expense',
                'source_id' => $expense->id,
                'memo' => 'Expense ' . ($expense->expense_number ?? $expense->id),
                'lines' => [
                    ['account_key' => 'expense.operating', 'debit' => $amount],
                    ['account_key' => 'expense.payable', 'credit' => $amount],
                ],
            ]);
        }, 'expense', $expense->id, $expense->company_id);
    }

    /** Dr Expense Payable / Cr tender for an expense payment. */
    public function postExpensePayment(ExpensePayment $payment): ?Journal
    {
        return $this->safely(function () use ($payment) {
            return $this->ledger->repost([
                'company_id' => $payment->company_id,
                'branch_id' => $payment->branch_id,
                'entry_date' => optional($payment->payment_date)->toDateString() ?? now()->toDateString(),
                'reference_number' => $payment->payment_no ?? null,
                'source_type' => 'expense_payment',
                'source_id' => $payment->id,
                'memo' => 'Expense payment #' . $payment->id,
                'lines' => [
                    ['account_key' => 'expense.payable', 'debit' => (float) $payment->amount],
                    self::tenderLine($payment, (float) $payment->amount, 'credit'),
                ],
            ]);
        }, 'expense_payment', $payment->id, $payment->company_id);
    }

    // ── Inventory adjustments ────────────────────────────────────────────

    /**
     * Dr/Cr Inventory ↔ Inventory Adjustments for the net value of a posted
     * stock adjustment (ADD increases inventory, SUBTRACT expends it).
     */
    public function postStockAdjustment(StockAdjustmentHeader $header): ?Journal
    {
        return $this->safely(function () use ($header) {
            $header->loadMissing(['items.product', 'items.batch']);

            $net = 0.0;
            foreach ($header->items as $item) {
                $cost = (float) ($item->batch?->unit_cost
                    ?? $item->product?->weighted_average_cost
                    ?? $item->product?->cost_price
                    ?? 0);
                $qty = (float) $item->adjusted_quantity;
                $net += ($item->direction === 'SUBTRACT' ? -1 : 1) * $qty * $cost;
            }
            $net = round($net, 4);

            if (abs($net) <= 0.0001) {
                return null;
            }

            $lines = [];
            $this->push($lines, 'sale.inventory', $net, 'debit');
            $this->push($lines, 'inventory.adjustment', $net, 'credit');

            return $this->ledger->repost([
                'company_id' => $header->company_id,
                'branch_id' => $header->branch_id,
                'entry_date' => optional($header->adjustment_date)->toDateString() ?? now()->toDateString(),
                'reference_number' => $header->reference_no,
                'source_type' => 'stock_adjustment',
                'source_id' => $header->id,
                'memo' => 'Stock adjustment ' . $header->reference_no,
                'lines' => $lines,
            ]);
        }, 'stock_adjustment', $header->id, $header->company_id);
    }

    // ── Payroll ──────────────────────────────────────────────────────────

    /**
     * Dr Payroll Expense (gross) / Cr Payroll Payable (net + advance
     * recovery) / Cr Tax Payable / Cr Payroll Deductions Payable
     * (non-advance deductions) when a payslip is approved.
     *
     * AC2 — payable carries only what the payslip-payment journal later
     * debits (net + advance recovery), so 2300 fully clears per payslip.
     * Loan/statutory/custom deductions are owed to third parties, not the
     * employee — they sit in 2350 until remitted.
     */
    public function postPayslipAccrual(Payslip $payslip): ?Journal
    {
        return $this->safely(function () use ($payslip) {
            $company = Company::withoutGlobalScopes()->find((int) $payslip->company_id);
            $baseCurrency = $company?->default_currency_code ?? 'USD';

            $rate1 = ($payslip->currency_code === $baseCurrency)
                ? 1.0
                : (float) ($payslip->fx_rate ?: ($company?->getExchangeRate($payslip->currency_code) ?? 1.0));

            $rate2 = ($payslip->currency_code_2 === $baseCurrency)
                ? 1.0
                : (float) ($payslip->fx_rate ?: ($company?->getExchangeRate($payslip->currency_code_2) ?? 1.0));

            $useBaseTwin = $this->payslipBaseTwin($payslip, $baseCurrency);
            if ($useBaseTwin && !$payslip->fx_rate && (!$company?->exchange_rates || empty($company->exchange_rates[$payslip->currency_code]))) {
                $gross1Raw = (float) $payslip->gross_pay;
                $gross2Raw = (float) $payslip->gross_pay_2;
                if ($gross1Raw > 0.0001 && $gross2Raw > 0.0001) {
                    $rate1 = round($gross2Raw / $gross1Raw, 8);
                }
            }

            // Leg 1 in base currency
            $gross1 = round((float) $payslip->gross_pay * $rate1, 4);
            $tax1 = round((float) $payslip->tax_amount * $rate1, 4);
            $deductions1 = round((float) $payslip->total_deductions * $rate1, 4);
            $adv1 = round($this->advanceRecoveryAmount($payslip, $payslip->currency_code) * $rate1, 4);
            $otherDeductions1 = round(max(0.0, $deductions1 - $adv1), 4);

            // Leg 2 in base currency — exists whenever the second leg carries
            // ANY ledger-relevant amount; a leg-2 deduction with zero leg-2
            // gross (e.g. an SSP deduction on a USD payslip) is still owed to
            // a third party and must not vanish from deductions_payable.
            $hasLeg2 = (bool) $payslip->currency_code_2 && !$useBaseTwin && (
                abs((float) $payslip->gross_pay_2) > 0.0001
                || abs((float) $payslip->net_pay_2) > 0.0001
                || abs((float) $payslip->total_deductions_2) > 0.0001
                || abs((float) $payslip->tax_amount_2) > 0.0001
            );
            $gross2 = $hasLeg2 ? round((float) $payslip->gross_pay_2 * $rate2, 4) : 0.0;
            $tax2 = $hasLeg2 ? round((float) $payslip->tax_amount_2 * $rate2, 4) : 0.0;
            $deductions2 = $hasLeg2 ? round((float) $payslip->total_deductions_2 * $rate2, 4) : 0.0;
            $adv2 = $hasLeg2 ? round($this->advanceRecoveryAmount($payslip, $payslip->currency_code_2) * $rate2, 4) : 0.0;
            $otherDeductions2 = round(max(0.0, $deductions2 - $adv2), 4);

            $gross = round($gross1 + $gross2, 4);
            $tax = round($tax1 + $tax2, 4);
            $otherDeductions = round($otherDeductions1 + $otherDeductions2, 4);
            $owed = round($gross - $tax - $otherDeductions, 4);

            if ($gross <= 0.0001) {
                return null;
            }

            $lines = [];
            $this->push($lines, 'payroll.expense', $gross, 'debit');
            $this->push($lines, 'payroll.payable', $owed, 'credit');
            $this->push($lines, 'payroll.tax_payable', $tax, 'credit');
            $this->push($lines, 'payroll.deductions_payable', $otherDeductions, 'credit');

            $fxData = [];
            if ($useBaseTwin) {
                $fxData = $this->payslipFxEntry($payslip, $baseCurrency, true, (float) $payslip->gross_pay);
            } elseif ($hasLeg2 && $payslip->currency_code_2 !== $baseCurrency) {
                $fxData = [
                    'currency_code' => $payslip->currency_code_2,
                    'fx_rate' => $rate2,
                    'foreign_amount' => round((float) $payslip->gross_pay_2, 4),
                ];
            } elseif ($payslip->currency_code && $payslip->currency_code !== $baseCurrency) {
                $fxData = [
                    'currency_code' => $payslip->currency_code,
                    'fx_rate' => $rate1,
                    'foreign_amount' => round((float) $payslip->gross_pay, 4),
                ];
            }

            return $this->ledger->repost([
                'company_id' => $payslip->company_id,
                'branch_id' => $payslip->branch_id,
                'entry_date' => optional($payslip->pay_date)->toDateString() ?? now()->toDateString(),
                'reference_number' => $payslip->payslip_number ?? null,
                'source_type' => 'payslip_accrual',
                'source_id' => $payslip->id,
                'memo' => 'Payroll accrual — payslip #' . $payslip->id,
                'lines' => $lines,
            ] + $fxData);
        }, 'payslip_accrual', $payslip->id, $payslip->company_id);
    }

    /**
     * Dr Payroll Payable (net + advance recovery) / Cr tender (net)
     * / Cr Employee Advances (advance deductions recovered) when a
     * payslip is marked paid.
     */
    public function postPayslipPayment(Payslip $payslip): ?Journal
    {
        return $this->safely(function () use ($payslip) {
            $company = Company::withoutGlobalScopes()->find((int) $payslip->company_id);
            $baseCurrency = $company?->default_currency_code ?? 'USD';

            $rate1 = ($payslip->currency_code === $baseCurrency)
                ? 1.0
                : (float) ($payslip->fx_rate ?: ($company?->getExchangeRate($payslip->currency_code) ?? 1.0));

            $rate2 = ($payslip->currency_code_2 === $baseCurrency)
                ? 1.0
                : (float) ($payslip->fx_rate ?: ($company?->getExchangeRate($payslip->currency_code_2) ?? 1.0));

            $useBaseTwin = $this->payslipBaseTwin($payslip, $baseCurrency);
            if ($useBaseTwin && !$payslip->fx_rate && (!$company?->exchange_rates || empty($company->exchange_rates[$payslip->currency_code]))) {
                $gross1Raw = (float) $payslip->gross_pay;
                $gross2Raw = (float) $payslip->gross_pay_2;
                if ($gross1Raw > 0.0001 && $gross2Raw > 0.0001) {
                    $rate1 = round($gross2Raw / $gross1Raw, 8);
                }
            }

            $net1 = round((float) $payslip->net_pay * $rate1, 4);
            $adv1 = round($this->advanceRecoveryAmount($payslip, $payslip->currency_code) * $rate1, 4);

            // Same leg-2 rule as the accrual: any non-zero leg-2 amount
            // (incl. a negative net from a deduction-only second leg) means
            // the leg is real and its net must flow into the tender split.
            $hasLeg2 = (bool) $payslip->currency_code_2 && !$useBaseTwin && (
                abs((float) $payslip->gross_pay_2) > 0.0001
                || abs((float) $payslip->net_pay_2) > 0.0001
                || abs((float) $payslip->total_deductions_2) > 0.0001
                || abs((float) $payslip->tax_amount_2) > 0.0001
            );
            $net2 = $hasLeg2 ? round((float) $payslip->net_pay_2 * $rate2, 4) : 0.0;
            $adv2 = $hasLeg2 ? round($this->advanceRecoveryAmount($payslip, $payslip->currency_code_2) * $rate2, 4) : 0.0;

            $totalNet = round($net1 + $net2, 4);
            $advanceRecovery = round($adv1 + $adv2, 4);

            if ($totalNet <= 0.0001 && $advanceRecovery <= 0.0001) {
                return null;
            }

            $lines = [
                ['account_key' => 'payroll.payable', 'debit' => $totalNet + $advanceRecovery],
            ];

            // Dual payment account tender line(s)
            if ($payslip->payment_account_id_2 && $net2 > 0.0001) {
                if ($net1 > 0.0001) {
                    $lines[] = self::tenderLine($payslip, $net1, 'credit');
                }
                $lines[] = ['account_id' => (int) $payslip->payment_account_id_2, 'credit' => $net2];
            } else {
                if ($totalNet > 0.0001) {
                    $lines[] = self::tenderLine($payslip, $totalNet, 'credit');
                }
            }

            if ($advanceRecovery > 0.0001) {
                $lines[] = ['account_key' => 'payroll.employee_advances', 'credit' => $advanceRecovery];
            }

            $fxData = [];
            if ($useBaseTwin) {
                $fxData = $this->payslipFxEntry($payslip, $baseCurrency, true, (float) $payslip->net_pay);
            } elseif ($hasLeg2 && $payslip->currency_code_2 !== $baseCurrency) {
                $fxData = [
                    'currency_code' => $payslip->currency_code_2,
                    'fx_rate' => $rate2,
                    'foreign_amount' => round((float) $payslip->net_pay_2, 4),
                ];
            } elseif ($payslip->currency_code && $payslip->currency_code !== $baseCurrency) {
                $fxData = [
                    'currency_code' => $payslip->currency_code,
                    'fx_rate' => $rate1,
                    'foreign_amount' => round((float) $payslip->net_pay, 4),
                ];
            }

            return $this->ledger->repost([
                'company_id' => $payslip->company_id,
                'branch_id' => $payslip->branch_id,
                'entry_date' => optional($payslip->pay_date)->toDateString() ?? now()->toDateString(),
                'reference_number' => $payslip->payslip_number ?? null,
                'source_type' => 'payslip_payment',
                'source_id' => $payslip->id,
                'memo' => 'Payroll payment — payslip #' . $payslip->id,
                'lines' => $lines,
            ] + $fxData);
        }, 'payslip_payment', $payslip->id, $payslip->company_id);
    }

    /** Company default currency — the ledger's single base currency. */
    private function companyCurrency(int $companyId): string
    {
        return Company::withoutGlobalScopes()->whereKey($companyId)->value('default_currency_code') ?? 'USD';
    }

    /**
     * True when the payslip documents a foreign currency whose twin fields
     * (*_2) are denominated in company base — meaning the correct ledger
     * amounts live in the _2 columns, not the primary ones.
     */
    private function payslipBaseTwin(Payslip $payslip, string $baseCurrency): bool
    {
        return (bool) $payslip->currency_code
            && $payslip->currency_code !== $baseCurrency
            && $payslip->currency_code_2 === $baseCurrency
            && (float) $payslip->gross_pay > 0.0001
            && (float) $payslip->gross_pay_2 > 0.0001;
    }

    /**
     * FX capture for payslip postings. When the payslip is in a
     * non-base currency, stamp the document currency, the implied rate
     * (derivable only when the twin columns carry base amounts) and the
     * document-currency total — conversions stop being invisible.
     * fx_rate convention: base = foreign × fx_rate.
     */
    private function payslipFxEntry(Payslip $payslip, string $baseCurrency, bool $useBaseTwin, float $docAmount): array
    {
        if (! $payslip->currency_code || $payslip->currency_code === $baseCurrency) {
            return [];
        }

        return [
            'currency_code' => $payslip->currency_code,
            'fx_rate' => $useBaseTwin
                ? round((float) $payslip->gross_pay_2 / (float) $payslip->gross_pay, 8)
                : null,
            'foreign_amount' => round($docAmount, 4),
        ];
    }

    /**
     * Advance-salary recovery actually deducted on this payslip — reads the
     * frozen payslip_items snapshot whose name matches the company's
     * ADVANCE_SALARY deduction, so recovery always equals what was deducted.
     */
    private function advanceRecoveryAmount(Payslip $payslip, ?string $currencyCode = null): float
    {
        $names = \App\Models\HRMbot\Deduction::withoutGlobalScopes()
            ->where('company_id', $payslip->company_id)
            ->where('code', 'ADVANCE_SALARY')
            ->pluck('name');

        if ($names->isEmpty()) {
            return 0.0;
        }

        $query = $payslip->items()
            ->where('type', 'deduction')
            ->whereIn('name', $names);

        if ($currencyCode) {
            $query->where('currency_code', $currencyCode);
        }

        return round((float) $query->sum('amount'), 4);
    }

    // ── POS register ─────────────────────────────────────────────────────

    /**
     * Cash In/Out of a register drawer.
     *   PAYIN:  Dr cash account / Cr contra (register.payin or chosen account)
     *   PAYOUT: Dr contra (register.payout or chosen account) / Cr cash
     */
    public function postRegisterMovement(PosRegisterMovement $movement): ?Journal
    {
        return $this->safely(function () use ($movement) {
            $amount = round((float) $movement->amount, 4);
            if ($amount <= 0.0001) {
                return null;
            }

            $movement->loadMissing('register');
            $isPayin = $movement->type === 'PAYIN';
            $cashLine = $this->registerCashLine($movement->register, $movement->payment_account_id, $amount, $isPayin ? 'debit' : 'credit');
            $contraLine = $movement->contra_account_id
                ? ['account_id' => (int) $movement->contra_account_id, $isPayin ? 'credit' : 'debit' => $amount]
                : ['account_key' => $isPayin ? 'register.payin' : 'register.payout', $isPayin ? 'credit' : 'debit' => $amount];

            return $this->ledger->post([
                'company_id' => $movement->company_id,
                'branch_id' => $movement->branch_id ?? $movement->register?->branch_id,
                'entry_date' => optional($movement->created_at)->toDateString() ?? now()->toDateString(),
                'source_type' => 'pos_register_movement',
                'source_id' => $movement->id,
                'memo' => 'Register ' . ($isPayin ? 'pay-in' : 'pay-out') . ' — ' . ($movement->register?->register_no ?? '') . ($movement->reason ? ': ' . $movement->reason : ''),
                'lines' => [$cashLine, $contraLine],
            ]);
        }, 'pos_register_movement', $movement->id, $movement->company_id);
    }

    // ── Customer deposits ────────────────────────────────────────────────

    /**
     * Mapped account id for an event key, or null when unmapped — lets
     * callers point a register movement's contra side at a liability
     * (e.g. Customer Deposits) without importing module classes.
     */
    public function accountIdForKey(string $key, int $companyId, ?int $branchId = null): ?int
    {
        try {
            return $this->ledger->resolveAccountId($key, $companyId, $branchId);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Non-drawer customer deposit (mobile money, bank, cheque) or its refund.
     *   Receive: Dr tender / Cr Customer Deposits
     *   Refund:  Dr Customer Deposits / Cr tender
     * Cash deposits go through a register PAYIN/PAYOUT movement instead, so
     * the drawer's Z-report counts them.
     *
     * @param  array{company_id:int, branch_id:?int, source_type:string, source_id:int, amount:float,
     *               payment_method:string, payment_account_id:?int, reference:?string, date:?string,
     *               memo:string, refund?:bool}  $entry
     */
    public function postCustomerDeposit(array $entry): ?Journal
    {
        return $this->safely(function () use ($entry) {
            $amount = round((float) $entry['amount'], 4);
            if ($amount <= 0.0001) {
                return null;
            }
            $refund = (bool) ($entry['refund'] ?? false);
            $tender = (object) ['payment_account_id' => $entry['payment_account_id'] ?? null, 'payment_method' => $entry['payment_method']];

            return $this->ledger->post([
                'company_id' => $entry['company_id'],
                'branch_id' => $entry['branch_id'] ?? null,
                'entry_date' => $entry['date'] ?? now()->toDateString(),
                'reference_number' => $entry['reference'] ?? null,
                'source_type' => $entry['source_type'],
                'source_id' => $entry['source_id'],
                'memo' => $entry['memo'],
                'lines' => [
                    self::tenderLine($tender, $amount, $refund ? 'credit' : 'debit'),
                    ['account_key' => 'sale.customer_deposits', $refund ? 'debit' : 'credit' => $amount],
                ],
            ]);
        }, $entry['source_type'], (int) $entry['source_id'], (int) $entry['company_id']);
    }

    /**
     * Register closing variance — cash short/over against the drawer's
     * payment account.
     *   Short (variance < 0): Dr Cash Shortage / Cr cash
     *   Over  (variance > 0): Dr cash / Cr Cash Overage
     */
    public function postRegisterVariance(PosRegister $register): ?Journal
    {
        return $this->safely(function () use ($register) {
            $variance = round((float) $register->variance, 4);
            if (abs($variance) <= 0.0001) {
                return null;
            }

            $amount = abs($variance);
            $short = $variance < 0;
            $cashLine = $this->registerCashLine($register, null, $amount, $short ? 'credit' : 'debit');
            $contraLine = ['account_key' => $short ? 'register.cash_short' : 'register.cash_over', $short ? 'debit' : 'credit' => $amount];

            return $this->ledger->post([
                'company_id' => $register->company_id,
                'branch_id' => $register->branch_id,
                'entry_date' => optional($register->closed_at)->toDateString() ?? now()->toDateString(),
                'reference_number' => $register->register_no,
                'source_type' => 'pos_register_variance',
                'source_id' => $register->id,
                'memo' => 'Register ' . ($short ? 'cash shortage' : 'cash overage') . ' — ' . $register->register_no,
                'lines' => [$cashLine, $contraLine],
            ]);
        }, 'pos_register_variance', $register->id, $register->company_id);
    }

    /** Cash-side line for register postings: explicit account → register's
     *  account → tender.cash mapping. */
    private function registerCashLine(?PosRegister $register, ?int $explicitAccountId, float $amount, string $side): array
    {
        $accountId = $explicitAccountId ?? $register?->payment_account_id;
        if ($accountId) {
            return ['account_id' => (int) $accountId, $side => $amount];
        }

        return ['account_key' => 'tender.cash', $side => $amount];
    }

    // ── Advance salary ───────────────────────────────────────────────────

    /**
     * Dr Employee Advances / Cr tender when an advance salary request is
     * disbursed (approved).
     */
    public function postAdvanceSalaryDisbursement(AdvanceSalaryRequest $advance): ?Journal
    {
        return $this->safely(function () use ($advance) {
            $amount = round((float) $advance->amount, 4);
            if ($amount <= 0.0001) {
                return null;
            }

            return $this->ledger->post([
                'company_id' => $advance->company_id,
                'branch_id' => $advance->branch_id,
                'entry_date' => optional($advance->processed_at)->toDateString() ?? now()->toDateString(),
                'source_type' => 'advance_salary',
                'source_id' => $advance->id,
                'memo' => 'Advance salary — ' . ($advance->employee?->name ?? 'employee') . ' (request #' . $advance->id . ')',
                'lines' => [
                    ['account_key' => 'payroll.employee_advances', 'debit' => $amount],
                    self::tenderLine($advance, $amount, 'credit'),
                ],
            ]);
        }, 'advance_salary', $advance->id, $advance->company_id);
    }

    // ── shared helpers ───────────────────────────────────────────────────

    /**
     * Void the journals for an operational source (cancel/delete paths) by
     * posting mirror reversals. The original journals stay in the ledger
     * marked 'voided' and linked to their reversal, so the audit trail
     * outlives the deleted document — balances unwind to the same net
     * effect a hard delete would produce.
     */
    public function voidSource(string $sourceType, int $sourceId, int $companyId, ?string $memo = null): ?Journal
    {
        return $this->safely(function () use ($sourceType, $sourceId, $companyId, $memo) {
            Journal::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->where('status', 'posted')
                ->with('lines')
                ->get()
                ->each(fn ($journal) => $this->ledger->reverse(
                    $journal,
                    $memo ?? "Voided — source {$sourceType} #{$sourceId} removed"
                ));

            // The source record is gone — a stored posting-failure flag would
            // be orphaned noise, clear it inside the same transaction.
            PostingFailure::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->delete();

            return null;
        }, $sourceType, $sourceId, $companyId);
    }

    /**
     * Void every journal raised by a sale — the pos_sale document journal
     * plus each posted pos_sale_payment journal. Revert/convert/delete
     * paths call this BEFORE removing payment rows so each collected
     * payment keeps a mirror reversal as its surviving money trail.
     */
    public function voidSale(Sale $sale, ?string $memo = null): void
    {
        $sale->loadMissing('payments');

        $this->voidSource('pos_sale', (int) $sale->id, (int) $sale->company_id, $memo);

        foreach ($sale->payments as $payment) {
            $this->voidSource('pos_sale_payment', (int) $payment->id, (int) $payment->company_id, $memo);
        }
    }

    /**
     * Repost a restored sale. Payment journals go FIRST so postSale treats
     * them as externally posted and never double-counts tender debits.
     */
    public function repostSale(Sale $sale): void
    {
        $sale->loadMissing('payments');

        foreach ($sale->payments as $payment) {
            $this->postSalePayment($payment);
        }

        $this->postSale($sale->fresh());
    }

    public static function tenderKey(?string $method): string
    {
        return 'tender.' . strtolower($method ?: 'other');
    }

    /**
     * Build a tender line for a payment/refund record. When the payment
     * names a specific payment account (payment_account_id), post to that
     * CoA account directly; otherwise fall back to the tender.* mapping.
     */
    private static function tenderLine($model, float $amount, string $side, string $methodField = 'payment_method'): array
    {
        if (!empty($model->payment_account_id)) {
            return ['account_id' => (int) $model->payment_account_id, $side => $amount];
        }

        return ['account_key' => self::tenderKey($model->{$methodField} ?? null), $side => $amount];
    }

    /**
     * Append a line, skipping zero amounts and flipping negative amounts onto
     * the opposite side so callers can pass signed figures.
     */
    private function push(array &$lines, string $key, float $amount, string $side): void
    {
        if (abs($amount) <= 0.0001) {
            return;
        }

        $effectiveSide = $amount > 0 ? $side : ($side === 'debit' ? 'credit' : 'debit');
        $lines[] = ['account_key' => $key, $effectiveSide => abs($amount)];
    }

    /**
     * Run a posting closure. On success any stored failure flag for the
     * source is cleared (repost self-heals). On failure the error is
     * logged, flagged in acc_posting_failures and written to the audit
     * log — all inside the caller's transaction so the flag commits
     * exactly when the operation does. With accounting.required enabled
     * the exception is rethrown as a 422 so the operation rolls back.
     */
    private function safely(callable $fn, string $sourceType, ?int $sourceId, ?int $companyId): ?Journal
    {
        try {
            $result = $fn();

            if ($companyId && $sourceId) {
                $this->clearFailure($sourceType, $sourceId, $companyId);
            }

            return $result;
        } catch (\Throwable $e) {
            Log::error('PostingService: accounting post failed', [
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'error' => $e->getMessage(),
            ]);

            if ($companyId && $sourceId) {
                $this->recordFailure($sourceType, $sourceId, $companyId, $e);
            }

            if (config('accounting.required')) {
                throw new HttpResponseException(response()->json([
                    'message' => __('Accounting posting failed and ACCOUNTING_REQUIRED is enabled — the operation was rolled back. :error', ['error' => $e->getMessage()]),
                ], 422));
            }

            return null;
        }
    }

    /** Persist (or refresh) the posting-failure flag + audit event. */
    private function recordFailure(string $sourceType, int $sourceId, int $companyId, \Throwable $e): void
    {
        try {
            $failure = PostingFailure::withoutGlobalScopes()->updateOrCreate(
                ['company_id' => $companyId, 'source_type' => $sourceType, 'source_id' => $sourceId],
                ['error' => Str::limit($e->getMessage(), 1000, '')]
            );

            // Alert the people who can repost: first occurrence or once a
            // day while the failure keeps re-arming. Notification problems
            // are contained inside notifyFailure so they can't poison the
            // caller's transaction.
            if ($failure->wasRecentlyCreated
                || ! $failure->notified_at
                || $failure->notified_at->lt(now()->subDay())) {
                $this->notifyFailure($failure);
            }

            AuditLog::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                // Company-level failure record — the actor's session branch
                // says nothing about which document failed to post.
                'branch_id' => null,
                'user_id' => Auth::id(),
                'module' => 'Accounting',
                'action' => 'posting_failed',
                'subject_type' => $sourceType,
                'subject_id' => $sourceId,
                'subject_name' => $sourceType . ' #' . $sourceId,
                'description' => 'Journal posting failed: ' . Str::limit($e->getMessage(), 500, ''),
                'new_values' => ['error' => Str::limit($e->getMessage(), 1000, '')],
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        } catch (\Throwable $ignored) {
            // Failure-recording must never break the caller's transaction —
            // e.g. when the original error already poisoned the connection.
        }
    }

    /**
     * Send the posting-failure alert to company members who can act on it —
     * admins and accounting.manage holders. Stamps notified_at so retries
     * don't re-mail for a day. Never throws: alert delivery must not break
     * the transaction that flagged the failure.
     */
    private function notifyFailure(PostingFailure $failure): void
    {
        try {
            // Posting failures name cross-branch source ids and errors —
            // company-wide data, so only unrestricted members qualify
            // (a branch-restricted admin must not get them).
            $recipients = User::query()
                ->whereHas('companies', fn ($q) => $q->where('companies.id', $failure->company_id))
                ->get()
                ->filter(fn (User $u) =>
                    $u->accessibleBranchIds($failure->company_id) === null
                        && ($u->isAdmin() || $u->hasPermission('accounting.manage'))
                );

            if ($recipients->isNotEmpty()) {
                Notification::send($recipients, new AccountingPostingFailedNotification($failure));
            }

            $failure->forceFill(['notified_at' => now()])->save();
        } catch (\Throwable $ignored) {
        }
    }

    /** A successful post clears any stored flag for the same source. */
    private function clearFailure(string $sourceType, int $sourceId, int $companyId): void
    {
        try {
            PostingFailure::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->delete();
        } catch (\Throwable $ignored) {
        }
    }
}
