<?php

namespace App\Services\POSbot;

use App\Models\POSbot\Customer;
use App\Models\POSbot\CustomerCreditTransaction;
use Illuminate\Support\Facades\Auth;

/**
 * Customer store credit — money the business owes a customer, held as a
 * liability (Customer Deposits account via tender.store_credit) and
 * tracked operationally on customers.credit_balance.
 *
 * Every movement locks the customer row and writes an audit transaction
 * carrying the post-movement balance, so the running total can be
 * re-derived from customer_credit_transactions alone.
 */
class CustomerCreditService
{
    /** Credit issued (e.g. a sales-return refund taken as store credit). */
    public function issue(Customer $customer, float $amount, string $sourceType, ?int $sourceId, ?string $notes = null, ?int $branchId = null): CustomerCreditTransaction
    {
        $locked = Customer::lockForUpdate()->findOrFail($customer->id);
        $locked->credit_balance = (float) $locked->credit_balance + $amount;
        $locked->save();

        return CustomerCreditTransaction::create([
            'company_id' => $locked->company_id,
            // The ledger row lands on the SOURCE document's branch (sale,
            // refund) — the caller passes it; session only as a fallback.
            'branch_id' => $branchId ?? (session('current_branch_id') ?: null),
            'customer_id' => $locked->id,
            'type' => 'ISSUE',
            'amount' => $amount,
            'balance_after' => (float) $locked->credit_balance,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'notes' => $notes,
            'created_by' => Auth::id(),
        ]);
    }

    /**
     * Credit redeemed against a sale. Throws DomainException when the
     * balance cannot cover the amount — the sale-payment transaction
     * rolls back with it.
     */
    public function redeem(Customer $customer, float $amount, string $sourceType, ?int $sourceId, ?string $notes = null, ?int $branchId = null): CustomerCreditTransaction
    {
        $locked = Customer::lockForUpdate()->findOrFail($customer->id);

        if ((float) $locked->credit_balance < $amount - 0.0001) {
            throw new \DomainException(
                "Insufficient store credit for {$locked->name}. Available: "
                . number_format((float) $locked->credit_balance, 4)
                . ", requested: " . number_format($amount, 4)
            );
        }

        $locked->credit_balance = (float) $locked->credit_balance - $amount;
        $locked->save();

        return CustomerCreditTransaction::create([
            'company_id' => $locked->company_id,
            'branch_id' => $branchId ?? (session('current_branch_id') ?: null),
            'customer_id' => $locked->id,
            'type' => 'REDEEM',
            'amount' => $amount,
            'balance_after' => (float) $locked->credit_balance,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'notes' => $notes,
            'created_by' => Auth::id(),
        ]);
    }

    /** Credit restored (e.g. a redemption payment is deleted). */
    public function restore(Customer $customer, float $amount, string $sourceType, ?int $sourceId, ?string $notes = null, ?int $branchId = null): CustomerCreditTransaction
    {
        $locked = Customer::lockForUpdate()->findOrFail($customer->id);
        $locked->credit_balance = (float) $locked->credit_balance + $amount;
        $locked->save();

        return CustomerCreditTransaction::create([
            'company_id' => $locked->company_id,
            'branch_id' => $branchId ?? (session('current_branch_id') ?: null),
            'customer_id' => $locked->id,
            'type' => 'ADJUST',
            'amount' => $amount,
            'balance_after' => (float) $locked->credit_balance,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'notes' => $notes,
            'created_by' => Auth::id(),
        ]);
    }
}
