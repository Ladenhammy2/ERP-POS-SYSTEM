<?php

namespace Modules\Repair\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\AccountingPoster;
use App\Support\Idempotent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Repair\Models\RepDeposit;
use Modules\Repair\Models\RepDepositRefund;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Models\RepSetting;
use Modules\Repair\Services\RepairDepositService;

/**
 * Optional pre-repair deposits. Taking one is collecting money
 * (repair.invoices.manage); refunding is a separate, segregated grant
 * (repair.refund_deposits).
 */
class RepairDepositController extends Controller
{
    private const METHODS = 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED';

    public function index(RepJobSheet $jobSheet): JsonResponse
    {
        $settings = RepSetting::forCompany($jobSheet->company_id);
        $suggestPercent = (float) ($settings->deposit_suggest_percent ?? 0);

        return response()->json([
            'data' => $jobSheet->deposits()->with(['refunds.refunder:id,name', 'receiver:id,name'])->get(),
            'held_balance' => RepairDepositService::heldBalance($jobSheet),
            'suggested_amount' => $suggestPercent > 0 && $jobSheet->estimated_charge
                ? round((float) $jobSheet->estimated_charge * $suggestPercent / 100, 2)
                : null,
            'suggest_percent' => $suggestPercent,
        ]);
    }

    public function store(Request $request, RepJobSheet $jobSheet): JsonResponse
    {
        if ($existing = Idempotent::existing(RepDeposit::class, $request)) {
            return response()->json(['message' => __('Deposit :no already recorded.', ['no' => $existing->deposit_no]), 'replayed' => true, 'data' => $existing], 200);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999.9999'],
            'payment_method' => ['required', self::METHODS],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(),
                AccountingPoster::paymentAccountBranchRule($jobSheet->branch_id)],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $deposit = Idempotent::run($request, RepDeposit::class,
            fn () => DB::transaction(fn () => RepairDepositService::receive($jobSheet, $validated)));

        return response()->json([
            'message' => __('Deposit :no recorded.', ['no' => $deposit->deposit_no]),
            'replayed' => ! $deposit->wasRecentlyCreated,
            'data' => $deposit->fresh(),
        ], $deposit->wasRecentlyCreated ? 201 : 200);
    }

    public function refund(Request $request, RepDeposit $deposit): JsonResponse
    {
        if ($existing = Idempotent::existing(RepDepositRefund::class, $request, ['deposit_id' => $deposit->id])) {
            return response()->json(['message' => __('Refund already recorded.'), 'replayed' => true, 'data' => $existing], 200);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999.9999'],
            'payment_method' => ['required', self::METHODS],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(),
                AccountingPoster::paymentAccountBranchRule($deposit->branch_id)],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $validated['reason'] = trim($validated['reason']);

        $refund = Idempotent::run($request, RepDepositRefund::class,
            fn () => DB::transaction(fn () => RepairDepositService::refund($deposit, $validated)),
            ['deposit_id' => $deposit->id]);

        return response()->json([
            'message' => __('Deposit refund recorded.'),
            'replayed' => ! $refund->wasRecentlyCreated,
            'data' => $refund,
            'deposit' => $deposit->fresh(),
        ], $refund->wasRecentlyCreated ? 201 : 200);
    }
}
