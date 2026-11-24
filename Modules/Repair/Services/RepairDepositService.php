<?php

namespace Modules\Repair\Services;

use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PosRegisterMovement;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Support\AccountingPoster;
use App\Support\NumberSequence;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
use Modules\Repair\Models\RepDeposit;
use Modules\Repair\Models\RepDepositApplication;
use Modules\Repair\Models\RepDepositRefund;
use Modules\Repair\Models\RepJobSheet;

/**
 * Optional repair deposits — customer money held against a job.
 *
 * Money trail:
 *   receive  cash     → register PAYIN  (Dr drawer cash / Cr Customer Deposits) — counts on the Z-report
 *            non-cash → journal         (Dr tender      / Cr Customer Deposits)
 *   apply    invoice  → DEPOSIT sale payment (Dr Customer Deposits via tender.deposit) — no drawer cash
 *   refund   cash     → register PAYOUT (Dr Customer Deposits / Cr drawer cash)
 *            non-cash → journal         (Dr Customer Deposits / Cr tender)
 *
 * All methods must run inside the caller's transaction.
 */
final class RepairDepositService
{
    public static function receive(RepJobSheet $job, array $data): RepDeposit
    {
        $locked = self::lockOpenJob($job, 'take a deposit on');

        $method = $data['payment_method'];
        $amount = round((float) $data['amount'], 4);
        $register = PosRegister::assertDrawerForCash($method);
        $companyId = (int) $locked->company_id;
        // Money follows the job's branch, like repair invoices/payments.
        $branchId = $locked->branch_id;

        $deposit = RepDeposit::create([
            'client_request_id' => $data['client_request_id'] ?? null,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'job_sheet_id' => $locked->id,
            'deposit_no' => self::nextDepositNo($companyId),
            'amount' => $amount,
            'payment_method' => $method,
            'payment_account_id' => $data['payment_account_id'] ?? null,
            'reference_no' => $data['reference_no'] ?? null,
            'notes' => $data['notes'] ?? null,
            'register_id' => $register?->id,
            'received_by' => Auth::id(),
        ]);

        $memo = "Repair deposit {$deposit->deposit_no} ({$locked->job_sheet_no})";
        if ($register) {
            $movement = self::drawerMovement($register, 'PAYIN', $amount, $memo, $companyId);
            $deposit->update(['register_movement_id' => $movement->id]);
        } else {
            app(AccountingPoster::class)->postCustomerDeposit(self::journalEntry($deposit, 'repair_deposit', $deposit->id, $amount, $method, $deposit->payment_account_id, $memo));
        }

        JobSheetService::logStatus($locked, $locked->status_id, $locked->status_id,
            "Deposit {$deposit->deposit_no} received: ".number_format($amount, 2)." ({$method})");
        RepairAudit::log('deposit_received', $locked, "{$memo} received: {$amount} via {$method}", null, $deposit->getAttributes());

        return $deposit;
    }

    public static function refund(RepDeposit $deposit, array $data): RepDepositRefund
    {
        $locked = RepDeposit::withoutGlobalScopes()->where('company_id', $deposit->company_id)
            ->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
        $job = RepJobSheet::withoutGlobalScopes()->find($locked->job_sheet_id);
        $amount = round((float) $data['amount'], 4);

        if ($amount > $locked->balance + 0.0001) {
            self::deny(__('Refund exceeds the deposit\'s remaining balance (:amount).', ['amount' => number_format($locked->balance, 2)]));
        }
        if ((int) $locked->received_by === (int) Auth::id() && ! Auth::user()?->hasPermission('repair.manage')) {
            self::deny(__('You cannot refund a deposit you received — ask a manager.'));
        }

        $method = $data['payment_method'];
        $register = PosRegister::assertDrawerForCash($method);

        $refund = RepDepositRefund::create([
            'client_request_id' => $data['client_request_id'] ?? null,
            'company_id' => $locked->company_id,
            'branch_id' => $locked->branch_id,
            'deposit_id' => $locked->id,
            'amount' => $amount,
            'payment_method' => $method,
            'payment_account_id' => $data['payment_account_id'] ?? null,
            'register_id' => $register?->id,
            'reason' => $data['reason'],
            'refunded_by' => Auth::id(),
        ]);

        $memo = "Repair deposit refund {$locked->deposit_no} ({$job?->job_sheet_no}): {$data['reason']}";
        if ($register) {
            $movement = self::drawerMovement($register, 'PAYOUT', $amount, $memo, (int) $locked->company_id);
            $refund->update(['register_movement_id' => $movement->id]);
        } else {
            app(AccountingPoster::class)->postCustomerDeposit(self::journalEntry($locked, 'repair_deposit_refund', $refund->id, $amount, $method, $refund->payment_account_id, $memo) + ['refund' => true]);
        }

        $locked->update(['refunded_amount' => round((float) $locked->refunded_amount + $amount, 4)]);

        if ($job) {
            JobSheetService::logStatus($job, $job->status_id, $job->status_id,
                "Deposit {$locked->deposit_no} refunded: ".number_format($amount, 2)." ({$method}) — {$data['reason']}");
        }
        RepairAudit::log('deposit_refunded', $locked, $memo, ['balance' => $locked->balance + $amount], $refund->getAttributes(), 'RepDeposit', $locked->deposit_no);

        return $refund;
    }

    /**
     * Apply the job's held deposits to its new invoice, oldest first, up to
     * $due. Each application is a DEPOSIT sale payment — it settles the sale
     * without adding cash to any drawer. Returns the amount applied.
     */
    public static function applyToSale(RepJobSheet $job, Sale $sale, float $due): float
    {
        $applied = 0.0;
        $deposits = RepDeposit::withoutGlobalScopes()
            ->where('company_id', $job->company_id)
            ->where('job_sheet_id', $job->id)
            ->orderBy('id')->lockForUpdate()->get();

        foreach ($deposits as $deposit) {
            $take = round(min($deposit->balance, $due - $applied), 4);
            if ($take <= 0.0001) {
                continue;
            }

            $payment = SalePayment::create([
                'company_id' => $sale->company_id,
                'branch_id' => $sale->branch_id,
                'payment_no' => SalePayment::generatePaymentNo(),
                'sale_id' => $sale->id,
                'payment_date' => now(),
                'amount' => $take,
                'tendered_amount' => $take,
                'change_given' => 0,
                'payment_method' => 'DEPOSIT',
                'reference_no' => $deposit->deposit_no,
                'notes' => "Deposit {$deposit->deposit_no} applied",
                'created_by' => Auth::id(),
                'collected_by' => $deposit->received_by,
            ]);
            RepDepositApplication::create([
                'company_id' => $job->company_id,
                'deposit_id' => $deposit->id,
                'sale_id' => $sale->id,
                'sale_payment_id' => $payment->id,
                'amount' => $take,
                'created_by' => Auth::id(),
            ]);
            $deposit->update(['applied_amount' => round((float) $deposit->applied_amount + $take, 4)]);
            $applied += $take;
        }

        return round($applied, 4);
    }

    /**
     * Invoice void: hand applied deposit money back to the deposits so it
     * can be applied to the re-bill (or refunded). Call AFTER the sale's
     * journals are voided — the DEPOSIT payments are then removed.
     */
    public static function unapplyForSale(Sale $sale): void
    {
        $applications = RepDepositApplication::withoutGlobalScopes()
            ->where('company_id', $sale->company_id)
            ->where('sale_id', $sale->id)
            ->whereNull('reversed_at')
            ->get();

        foreach ($applications as $application) {
            $deposit = RepDeposit::withoutGlobalScopes()->whereKey($application->deposit_id)->lockForUpdate()->first();
            $deposit?->update(['applied_amount' => max(0, round((float) $deposit->applied_amount - (float) $application->amount, 4))]);
            $application->update(['reversed_at' => now()]);
            if ($application->sale_payment_id) {
                SalePayment::withoutGlobalScopes()->whereKey($application->sale_payment_id)->delete();
            }
        }
    }

    /** Unapplied, unrefunded deposit money still held on the job. */
    public static function heldBalance(RepJobSheet $job): float
    {
        return round((float) RepDeposit::withoutGlobalScopes()
            ->where('company_id', $job->company_id)
            ->where('job_sheet_id', $job->id)
            ->selectRaw('COALESCE(SUM(amount - applied_amount - refunded_amount), 0) as held')
            ->value('held'), 4);
    }

    private static function lockOpenJob(RepJobSheet $job, string $action): RepJobSheet
    {
        $locked = RepJobSheet::withoutGlobalScopes()->where('company_id', $job->company_id)
            ->whereKey($job->id)->lockForUpdate()->first();

        if (! $locked || $locked->trashed()) {
            self::deny(__('This job sheet no longer exists.'), 404);
        }
        if ($locked->sale_id) {
            self::deny(__('Job :no is already invoiced — collect payment on the invoice instead.', ['no' => $locked->job_sheet_no]));
        }
        if ($locked->status?->is_terminal) {
            self::deny(__('Job :no is closed — you can\'t :action it.', ['no' => $locked->job_sheet_no, 'action' => $action]));
        }

        return $locked;
    }

    private static function drawerMovement(PosRegister $register, string $type, float $amount, string $memo, int $companyId): PosRegisterMovement
    {
        $poster = app(AccountingPoster::class);
        $movement = PosRegisterMovement::create([
            'company_id' => $companyId,
            'register_id' => $register->id,
            'branch_id' => $register->branch_id,
            // Contra side = Customer Deposits liability, not owner's equity.
            'contra_account_id' => $poster->accountIdForKey('sale.customer_deposits', $companyId, $register->branch_id),
            'type' => $type,
            'amount' => $amount,
            'reason' => mb_substr($memo, 0, 255),
            'created_by' => Auth::id(),
        ]);
        $poster->postRegisterMovement($movement);

        return $movement;
    }

    private static function journalEntry(RepDeposit $deposit, string $sourceType, int $sourceId, float $amount, string $method, ?int $accountId, string $memo): array
    {
        return [
            'company_id' => (int) $deposit->company_id,
            'branch_id' => $deposit->branch_id,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'amount' => $amount,
            'payment_method' => $method,
            'payment_account_id' => $accountId,
            'reference' => $deposit->deposit_no,
            'date' => now()->toDateString(),
            'memo' => $memo,
        ];
    }

    private static function nextDepositNo(int $companyId): string
    {
        $prefix = 'DEP-'.now()->format('Y').'-';
        $next = NumberSequence::nextForColumn("repair.deposit:{$companyId}:{$prefix}", 'rep_deposits', 'deposit_no', $prefix, ['company_id' => $companyId]);

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    private static function deny(string $message, int $status = 422): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], $status));
    }
}
