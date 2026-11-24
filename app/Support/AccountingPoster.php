<?php

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\In;

/**
 * Gateway to the Accounting module's posting engine.
 *
 * Core code calls posters through this shim instead of importing the
 * module's PostingService directly. The module binds 'accounting.poster'
 * in its service provider; when Modules/Accounting is absent or disabled,
 * every call no-ops (returns null) so operational flows — sales, payments,
 * purchases, payroll — keep working without a ledger.
 */
class AccountingPoster
{
    public function __call(string $method, array $args): mixed
    {
        $service = self::service();

        return ($service && method_exists($service, $method))
            ? $service->{$method}(...$args)
            : null;
    }

    public static function available(): bool
    {
        return self::service() !== null;
    }

    /**
     * Validation rule for payment_account_id on core payment records.
     * With Accounting installed it validates against acc_accounts; without
     * it the column is inert and only null is accepted.
     */
    public static function paymentAccountRule(): Exists|In
    {
        if (! self::available()) {
            return Rule::in([]);
        }

        return Rule::exists('acc_accounts', 'id')
            ->where('company_id', (int) session('current_company_id'))
            ->where('is_payment_account', true)
            ->where('is_active', true);
    }

    /**
     * Companion rule for paymentAccountRule() — the journal lands on the
     * subject record's branch (sale, job sheet, deposit), so a payment
     * account tagged to a DIFFERENT branch can never be a valid choice.
     * Company-level accounts (branch_id NULL) are usable everywhere —
     * same contract LedgerService::createLines enforces at posting; this
     * rejects the mismatch at validation instead of mid-transaction.
     *
     * @param  int|null  $subjectBranch  branch_id the money lands on
     */
    public static function paymentAccountBranchRule(?int $subjectBranch): \Closure
    {
        return function ($attribute, $value, $fail) use ($subjectBranch) {
            if (! self::available() || $value === null) {
                return;
            }
            $accountBranch = \Modules\Accounting\Models\Account::withoutGlobalScopes()
                ->where('company_id', (int) session('current_company_id'))
                ->whereKey($value)
                ->value('branch_id');

            if ($accountBranch !== null && (int) $accountBranch !== (int) $subjectBranch) {
                $fail('That payment account belongs to a different branch.');
            }
        };
    }

    /**
     * Runtime twin of paymentAccountBranchRule() for endpoints whose
     * subject branch is only known after validation (register opens —
     * the location is resolved mid-method — and sale-keyed refunds).
     */
    public static function assertPaymentAccountForBranch($accountId, ?int $subjectBranch): void
    {
        if (! self::available() || $accountId === null) {
            return;
        }

        $accountBranch = \Modules\Accounting\Models\Account::withoutGlobalScopes()
            ->where('company_id', (int) session('current_company_id'))
            ->whereKey($accountId)
            ->value('branch_id');

        if ($accountBranch !== null && (int) $accountBranch !== (int) $subjectBranch) {
            abort(422, __('That payment account belongs to a different branch.'));
        }
    }

    /**
     * Validation rule for generic account references (e.g. register
     * movement contra accounts). Only null is accepted without Accounting.
     */
    public static function accountRule(): Exists|In
    {
        if (! self::available()) {
            return Rule::in([]);
        }

        return Rule::exists('acc_accounts', 'id')
            ->where('company_id', (int) session('current_company_id'))
            ->where('is_active', true);
    }

    private static function service(): ?object
    {
        return app()->bound('accounting.poster') ? app('accounting.poster') : null;
    }
}
