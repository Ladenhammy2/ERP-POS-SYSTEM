<?php

namespace App\Services\POSbot;

use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Support\BranchScope;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Customer account ledger — invoices as debits, payments/returns as credits,
 * with a running balance. Used by the CRM portal, the customer ledger report
 * and the monthly statement mailer.
 */
class CustomerLedgerService
{
    /**
     * The rich ledger used by the customer reports screen/PDF and the
     * statement emails: COMPLETED sales as debits, payments and sales
     * returns as credits, plus totals. Safe to call from console — all
     * queries are unscoped and filtered by the customer's company.
     */
    public function reportLedger(Customer $customer, ?string $dateFrom = null, ?string $dateTo = null, ?string $branchId = null): array
    {
        $walkInId = $this->walkInCustomerId((int) $customer->company_id);
        $isWalkIn = $walkInId && $customer->id == $walkInId;

        // Sales (debit entries)
        $salesQuery = Sale::withoutGlobalScopes()
            ->where('company_id', $customer->company_id)
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->with('branch:id,name');
        if ($isWalkIn) {
            $salesQuery->where(function ($q) use ($customer) {
                $q->where('customer_id', $customer->id)->orWhereNull('customer_id');
            });
        } else {
            $salesQuery->where('customer_id', $customer->id);
        }
        if ($dateFrom) $salesQuery->whereDate('sale_date', '>=', $dateFrom);
        if ($dateTo) $salesQuery->whereDate('sale_date', '<=', $dateTo);
        BranchScope::constrain($salesQuery, 'branch_id', $branchId);

        $totalInvoiceCount = (clone $salesQuery)->count();
        $totalInvoiceAmount = (float) (clone $salesQuery)->sum('grand_total');

        $saleEntries = $salesQuery->select(['id', 'invoice_no', 'sale_date', 'grand_total', 'payment_status', 'branch_id', 'sales_person_id'])
            ->with('salesPerson:id,name')
            ->get()
            ->map(function ($sale) use ($customer) {
                return [
                    'date' => $sale->sale_date?->format('Y-m-d'),
                    'sort' => $sale->sale_date?->format('Y-m-d') . ' 1',
                    'reference' => $sale->invoice_no,
                    'for_account' => $customer->name,
                    'type' => 'Sell',
                    'location' => $sale->branch?->name,
                    'payment_status' => $sale->payment_status === 'PAID' ? 'Paid' : ($sale->payment_status === 'PARTIALLY_PAID' ? 'Partial' : 'Due'),
                    'description' => 'SALES',
                    'debit' => (float) $sale->grand_total,
                    'credit' => 0.0,
                    'payment_method' => null,
                    'others' => $sale->salesPerson?->name,
                ];
            });

        // Payments (credit entries)
        $paymentsQuery = SalePayment::withoutGlobalScopes()
            ->with('branch:id,name')
            ->whereHas('sale', function ($q) use ($customer, $isWalkIn) {
                $q->withoutGlobalScopes()
                    ->where('company_id', $customer->company_id)
                    ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
                if ($isWalkIn) {
                    $q->where(function ($sq) use ($customer) {
                        $sq->where('customer_id', $customer->id)->orWhereNull('customer_id');
                    });
                } else {
                    $q->where('customer_id', $customer->id);
                }
            });
        if ($dateFrom) $paymentsQuery->whereDate('payment_date', '>=', $dateFrom);
        if ($dateTo) $paymentsQuery->whereDate('payment_date', '<=', $dateTo);
        BranchScope::constrain($paymentsQuery, 'branch_id', $branchId);

        $totalPaymentsAmount = (float) (clone $paymentsQuery)->sum('amount');

        $paymentEntries = $paymentsQuery->select(['id', 'payment_no', 'payment_date', 'amount', 'payment_method', 'reference_no', 'branch_id'])
            ->get()
            ->map(function ($payment) {
                return [
                    'date' => $payment->payment_date?->format('Y-m-d'),
                    'sort' => $payment->payment_date?->format('Y-m-d') . ' 2',
                    'reference' => $payment->payment_no,
                    'for_account' => str_replace('_', ' ', strtoupper($payment->payment_method ?? '')),
                    'type' => 'Payment',
                    'location' => $payment->branch?->name,
                    'payment_status' => null,
                    'description' => 'PAYMENT FOR ACCOUNT',
                    'debit' => 0.0,
                    'credit' => (float) $payment->amount,
                    'payment_method' => str_replace('_', ' ', ucwords(strtolower($payment->payment_method ?? ''))),
                    'others' => $payment->reference_no,
                ];
            });

        // Returns (credit entries) — only if the table exists
        $returnEntries = collect();
        $totalReturnAmount = 0.0;
        try {
            if (DB::getSchemaBuilder()->hasTable('sales_returns')) {
                $returnsQuery = DB::table('sales_returns')
                    ->where('company_id', $customer->company_id)
                    ->where('status', 'COMPLETED')
                    ->where(function ($q) use ($customer, $isWalkIn) {
                        if ($isWalkIn) {
                            $q->where('customer_id', $customer->id)->orWhereNull('customer_id');
                        } else {
                            $q->where('customer_id', $customer->id);
                        }
                    });
                if ($dateFrom) $returnsQuery->whereDate('return_date', '>=', $dateFrom);
                if ($dateTo) $returnsQuery->whereDate('return_date', '<=', $dateTo);
                BranchScope::constrain($returnsQuery, 'branch_id', $branchId);

                $totalReturnAmount = (float) (clone $returnsQuery)->sum('return_total');

                $returnEntries = $returnsQuery->get()->map(function ($ret) use ($customer) {
                    return [
                        'date' => $ret->return_date ?? null,
                        'sort' => ($ret->return_date ?? '') . ' 3',
                        'reference' => $ret->return_number ?? ('RET-' . $ret->id),
                        'for_account' => $customer->name,
                        'type' => 'Sales Return',
                        'location' => null,
                        'payment_status' => null,
                        'description' => 'SALES RETURN',
                        'debit' => 0.0,
                        'credit' => (float) ($ret->return_total ?? 0),
                        'payment_method' => null,
                        'others' => null,
                    ];
                });
            }
        } catch (\Throwable $e) {
            // sales_returns table not available — skip returns.
        }

        $entries = collect()
            ->concat($saleEntries)
            ->concat($paymentEntries)
            ->concat($returnEntries)
            ->sortBy('sort')
            ->values();

        $openingBalance = (float) ($customer->opening_balance ?? 0);
        $runningBalance = $openingBalance;
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        $rows = $entries->map(function ($entry) use (&$runningBalance, &$totalDebit, &$totalCredit) {
            $runningBalance += $entry['debit'] - $entry['credit'];
            $totalDebit += $entry['debit'];
            $totalCredit += $entry['credit'];

            return [
                'date' => $entry['date'],
                'reference' => $entry['reference'],
                'for_account' => $entry['for_account'],
                'type' => $entry['type'],
                'location' => $entry['location'],
                'payment_status' => $entry['payment_status'],
                'description' => $entry['description'],
                'debit' => $entry['debit'],
                'credit' => $entry['credit'],
                'balance' => $runningBalance,
                'payment_method' => $entry['payment_method'],
                'others' => $entry['others'],
            ];
        })->values();

        // Balance due mirrors the closing running balance (a positive balance = amount owed by customer).
        $balanceDue = max(0, $runningBalance);
        $advanceBalance = $runningBalance < 0 ? abs($runningBalance) : 0;

        return [
            'customer' => $customer,
            'opening_balance' => $openingBalance,
            'closing_balance' => $runningBalance,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'total_invoice_count' => $totalInvoiceCount,
            'total_invoice_amount' => $totalInvoiceAmount,
            'total_paid_amount' => $totalPaymentsAmount,
            'advance_balance' => $advanceBalance,
            'balance_due' => $balanceDue,
            'credit_balance' => (float) ($customer->credit_balance ?? 0),
            'entries' => $rows,
        ];
    }

    /**
     * Whether the customer has ledger activity inside the period, using the
     * same semantics as reportLedger (COMPLETED sales, payments, returns).
     */
    public function hasActivity(Customer $customer, Carbon $from, Carbon $to): bool
    {
        $walkInId = $this->walkInCustomerId((int) $customer->company_id);
        $isWalkIn = $walkInId && $customer->id == $walkInId;

        $customerScope = function ($q) use ($customer, $isWalkIn) {
            if ($isWalkIn) {
                $q->where('customer_id', $customer->id)->orWhereNull('customer_id');
            } else {
                $q->where('customer_id', $customer->id);
            }
        };

        $hasSales = Sale::withoutGlobalScopes()
            ->where('company_id', $customer->company_id)
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->where($customerScope)
            ->whereBetween('sale_date', [$from->toDateString(), $to->toDateString()])
            ->exists();

        if ($hasSales) {
            return true;
        }

        $hasPayments = SalePayment::withoutGlobalScopes()
            ->whereHas('sale', fn ($q) => $q->withoutGlobalScopes()
                ->where('company_id', $customer->company_id)
                ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                ->where($customerScope))
            ->whereBetween('payment_date', [$from->toDateString(), $to->toDateString()])
            ->exists();

        if ($hasPayments) {
            return true;
        }

        try {
            if (DB::getSchemaBuilder()->hasTable('sales_returns')) {
                return DB::table('sales_returns')
                    ->where('company_id', $customer->company_id)
                    ->where('status', 'COMPLETED')
                    ->where($customerScope)
                    ->whereBetween('return_date', [$from->toDateString(), $to->toDateString()])
                    ->exists();
            }
        } catch (\Throwable) {
        }

        return false;
    }

    private function walkInCustomerId(int $companyId): ?int
    {
        return once(fn () => Customer::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('name', 'like', '%walk%')
            ->value('id'));
    }

    /**
     * @return array{entries: Collection, opening_balance: float, closing_balance: float}
     */
    public function statement(Customer $customer, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $opening = (float) ($customer->opening_balance ?? 0);

        if ($from) {
            $opening += $this->netMovement($customer->id, $customer->company_id, null, $from->copy()->subDay());
        }

        $entries = $this->entries($customer->id, $customer->company_id, $from, $to);

        $balance = round($opening, 2);
        $entries = $entries->map(function ($entry) use (&$balance) {
            $balance = round($balance + $entry['debit'] - $entry['credit'], 2);
            $entry['balance'] = $balance;

            return $entry;
        })->values();

        return [
            'entries' => $entries,
            'opening_balance' => round($opening, 2),
            'closing_balance' => $balance,
        ];
    }

    private function entries(int $customerId, int $companyId, ?Carbon $from, ?Carbon $to): Collection
    {
        $sales = Sale::withoutGlobalScopes()
            ->where('customer_id', $customerId)
            ->where('company_id', $companyId)
            ->whereIn('payment_status', ['UNPAID', 'PARTIALLY_PAID', 'PAID'])
            ->tap(fn ($q) => BranchScope::constrain($q, 'branch_id'))
            ->when($from, fn ($q) => $q->where('sale_date', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->where('sale_date', '<=', $to->toDateString()))
            ->select('id', 'invoice_no', 'sale_date', 'grand_total')
            ->get()
            ->map(fn ($s) => [
                'date' => $s->sale_date,
                'description' => "Invoice {$s->invoice_no}",
                'debit' => (float) $s->grand_total,
                'credit' => 0.0,
            ]);

        $payments = SalePayment::withoutGlobalScopes()
            ->whereHas('sale', fn ($q) => $q->withoutGlobalScopes()
                ->where('customer_id', $customerId)
                ->where('company_id', $companyId))
            ->tap(fn ($q) => BranchScope::constrain($q, 'branch_id'))
            ->when($from, fn ($q) => $q->where('payment_date', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->where('payment_date', '<=', $to->toDateString()))
            ->select('id', 'sale_id', 'payment_date', 'amount', 'payment_method', 'reference_no')
            ->get()
            ->map(fn ($p) => [
                'date' => $p->payment_date,
                'description' => "Payment ({$p->payment_method})".($p->reference_no ? " — {$p->reference_no}" : ''),
                'debit' => 0.0,
                'credit' => (float) $p->amount,
            ]);

        return $sales->concat($payments)->sortBy('date')->values();
    }

    private function netMovement(int $customerId, int $companyId, ?Carbon $from, ?Carbon $to): float
    {
        return $this->entries($customerId, $companyId, $from, $to)
            ->reduce(fn ($carry, $e) => $carry + $e['debit'] - $e['credit'], 0.0);
    }
}
