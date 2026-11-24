<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpensePayment;
use App\Models\POSbot\PosRegister;
use App\Models\HRMbot\AuditLog;
use App\Support\AccountingPoster;
use App\Support\BackdatePolicy;
use App\Support\Idempotent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpensePaymentController extends Controller
{
    public function index(Expense $expense): JsonResponse
    {
        $payments = $expense->payments()
            ->with('creator:id,name')
            ->when(AccountingPoster::available(), fn ($q) => $q->with('paymentAccount:id,account_number,name'))
            ->orderBy('payment_date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json([
            'data' => $payments,
            'summary' => [
                'grand_total' => (float) $expense->amount,
                'amount_paid' => (float) $expense->amount_paid,
                'balance_due' => (float) $expense->balance_due,
                'payment_status' => $expense->payment_status,
            ],
        ]);
    }

    public function store(Request $request, Expense $expense): JsonResponse
    {
        if ($expense->status === 'CANCELLED') {
            return response()->json(['message' => __('Cannot add payments to a cancelled expense')], 422);
        }

        if ($expense->status !== 'APPROVED') {
            return response()->json(['message' => __('Only approved expenses can receive payments')], 422);
        }

        if ($existing = Idempotent::existing(ExpensePayment::class, $request, ['expense_id' => $expense->id])) {
            return $this->storeResponse($existing, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999.9999'],
            'payment_method' => ['required', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CARD,OTHER,CASH_UNLINKED'],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(), AccountingPoster::paymentAccountBranchRule($expense->branch_id)],
            'paid_from' => ['nullable', 'string', 'max:255'],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        BackdatePolicy::assert($validated['payment_date'], 'payment date', 'expense.backdate');

        $payment = Idempotent::run($request, ExpensePayment::class, fn () => DB::transaction(function () use ($request, $validated, $expense) {
            // The balance cap must be checked under the expense row lock — a
            // pre-transaction read of balance_due is stale by the time a
            // concurrent payment commits.
            $locked = Expense::whereKey($expense->id)->lockForUpdate()->firstOrFail();
            $balance = (float) $locked->balance_due;
            if ($validated['amount'] - $balance > 0.0001) {
                throw ValidationException::withMessages([
                    'amount' => "Payment amount exceeds the outstanding balance ({$balance}).",
                ]);
            }

            // Cash out of the till must move through the actor's open drawer
            // (422 register_required otherwise) so the Z-report counts it.
            $drawer = PosRegister::assertDrawerForCash($validated['payment_method']);

            $payment = ExpensePayment::create([
                ...Idempotent::attribute($request),
                'payment_no' => ExpensePayment::generatePaymentNo(),
                'expense_id' => $expense->id,
                'register_id' => $drawer?->id,
                'payment_date' => $validated['payment_date'],
                'amount' => $validated['amount'],
                'payment_method' => $validated['payment_method'],
                'payment_account_id' => $validated['payment_account_id'] ?? $drawer?->payment_account_id,
                'paid_from' => $validated['paid_from'] ?? null,
                'reference_no' => $validated['reference_no'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $expense->recomputePaymentStatus();

            app(AccountingPoster::class)->postExpensePayment($payment);

            if ($payment->wasRecentlyCreated) {
                $this->logAudit('payment_added', $expense, $payment);
            }

            return $payment;
        }), ['expense_id' => $expense->id]);

        if (! $payment->wasRecentlyCreated) {
            return $this->storeResponse($payment, true);
        }

        return $this->storeResponse($payment, false);
    }

    private function storeResponse(ExpensePayment $payment, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => __('Payment recorded successfully'),
            'replayed' => $replayed,
            'data' => $payment->load('creator:id,name'),
        ], 201);
    }

    public function update(Request $request, Expense $expense, ExpensePayment $payment): JsonResponse
    {
        if ($expense->status === 'CANCELLED') {
            return response()->json(['message' => __('Cannot edit payments on a cancelled expense')], 422);
        }

        if ($payment->expense_id !== $expense->id) {
            abort(404);
        }

        $validated = $request->validate([
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999.9999'],
            'payment_method' => ['required', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CARD,OTHER,CASH_UNLINKED'],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(), AccountingPoster::paymentAccountBranchRule($expense->branch_id)],
            'paid_from' => ['nullable', 'string', 'max:255'],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        BackdatePolicy::assert($validated['payment_date'], 'payment date', 'expense.backdate');

        $oldValues = $payment->getAttributes();

        DB::transaction(function () use ($validated, $expense, $payment, $oldValues) {
            // Same cap as store, checked under the expense row lock. The
            // edited payment's own amount is already inside amount_paid, so
            // the cap is the outstanding balance plus its existing amount.
            $locked = Expense::whereKey($expense->id)->lockForUpdate()->firstOrFail();
            $cap = (float) $locked->balance_due + (float) $payment->amount;
            if ($validated['amount'] - $cap > 0.0001) {
                throw ValidationException::withMessages([
                    'amount' => "Payment amount exceeds the outstanding balance ({$cap}).",
                ]);
            }

            // Re-gating cash: switching a non-cash payment to cash must go
            // through a drawer; keep the existing drawer link when the actor
            // has none open (permissioned manager editing a teller record).
            $drawer = PosRegister::assertDrawerForCash($validated['payment_method']);

            $payment->update([
                'payment_date' => $validated['payment_date'],
                'amount' => $validated['amount'],
                'payment_method' => $validated['payment_method'],
                'register_id' => $drawer?->id ?? $payment->register_id,
                'payment_account_id' => $validated['payment_account_id'] ?? $drawer?->payment_account_id,
                'paid_from' => $validated['paid_from'] ?? null,
                'reference_no' => $validated['reference_no'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            $expense->recomputePaymentStatus();

            app(AccountingPoster::class)->postExpensePayment($payment->fresh());

            $this->logAudit('payment_updated', $expense, $payment->fresh(), $oldValues);
        });

        return response()->json([
            'message' => __('Payment updated successfully'),
            'data' => $payment->fresh()->load('creator:id,name'),
        ]);
    }

    public function destroy(Expense $expense, ExpensePayment $payment): JsonResponse
    {
        if ($expense->status === 'CANCELLED') {
            return response()->json(['message' => __('Cannot delete payments on a cancelled expense')], 422);
        }

        if ($payment->expense_id !== $expense->id) {
            abort(404);
        }

        // Snapshot before delete — the audit row is the only evidence of
        // which payment (and how much) was pulled off the expense.
        $oldValues = $payment->getAttributes();

        DB::transaction(function () use ($expense, $payment, $oldValues) {
            $payment->delete();
            $expense->recomputePaymentStatus();

            app(AccountingPoster::class)->voidSource('expense_payment', $payment->id, $payment->company_id, 'Expense payment deleted');

            $this->logAudit('payment_deleted', $expense, $payment, $oldValues);
        });

        return response()->json(['message' => __('Payment deleted successfully')]);
    }

    private function logAudit(string $action, Expense $expense, $payment = null, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $expense->company_id ?? session('current_company_id'),
            'branch_id' => $expense->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'expense',
            'action' => $action,
            'subject_type' => 'Expense',
            'subject_id' => $expense->id,
            'subject_name' => $expense->expense_number,
            'description' => "Expense {$expense->expense_number} {$action}",
            'old_values' => $oldValues,
            'new_values' => $payment ? $payment->getAttributes() : null,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
