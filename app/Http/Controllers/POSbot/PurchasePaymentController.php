<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchasePayment;
use App\Support\AccountingPoster;
use App\Support\Idempotent;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PurchasePaymentController extends Controller
{
    public function index(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $payments = $purchaseOrder->payments()
            ->with(['goodsReceivedNote:id,grn_number', 'creator:id,name'])
            ->when(AccountingPoster::available(), fn ($q) => $q->with('paymentAccount:id,account_number,name'))
            ->orderBy('payment_date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json([
            'data' => $payments,
            'summary' => $this->summaryPayload($purchaseOrder),
        ]);
    }

    public function store(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        if ($existing = Idempotent::existing(PurchasePayment::class, $request, ['purchase_order_id' => $purchaseOrder->id])) {
            return $this->storeResponse($existing, $purchaseOrder->fresh(), true);
        }

        // F5 segregation of duties — the buyer who raised the PO must not
        // also record its payments (order + pay = pay a phantom supplier).
        // purchases.manage / purchases.order.manage is the deliberate
        // bypass for small teams where one seat does both.
        if ((int) $purchaseOrder->created_by === (int) Auth::id()
            && ! Auth::user()->hasPermission(['purchases.manage', 'purchases.order.manage'])) {
            return response()->json(['message' => __('You cannot record a payment on a purchase order you created.')], 422);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED'],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(), AccountingPoster::paymentAccountBranchRule($purchaseOrder->branch_id)],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $grandTotal = PurchaseOrder::receivedValueFor($purchaseOrder->id);
        $currentPaid = (float) $purchaseOrder->total_paid;
        $balanceDue = max(0, round($grandTotal - $currentPaid, 4));
        $amount = (float) $validated['amount'];

        if ($amount > $balanceDue + 0.01) {
            return response()->json([
                'message' => __('Payment amount (:p1) exceeds remaining balance due (:p2).', ['p1' => $amount, 'p2' => $balanceDue]),
            ], 422);
        }

        $payment = Idempotent::run($request, PurchasePayment::class, fn () => DB::transaction(function () use ($request, $purchaseOrder, $validated, $amount) {
            // Authoritative balance check under the PO row lock — the
            // pre-check above runs on a stale read; two concurrent payments
            // would both pass it and overshoot the receivable.
            $po = PurchaseOrder::whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();
            $grandTotal = PurchaseOrder::receivedValueFor($po->id);
            $balanceDue = max(0, round($grandTotal - (float) $po->total_paid, 4));
            if ($amount > $balanceDue + 0.01) {
                throw new HttpResponseException(response()->json([
                    'message' => __('Payment amount (:p1) exceeds remaining balance due (:p2).', ['p1' => $amount, 'p2' => $balanceDue]),
                ], 422));
            }

            // Cash out of the till must move through the actor's open drawer
            // (422 register_required otherwise) so the Z-report counts it.
            $drawer = PosRegister::assertDrawerForCash($validated['payment_method']);

            $payment = PurchasePayment::create([
                ...Idempotent::attribute($request),
                'company_id' => $po->company_id,
                'payment_no' => PurchasePayment::generatePaymentNo(),
                'purchase_order_id' => $po->id,
                'goods_received_note_id' => null,
                'register_id' => $drawer?->id,
                'payment_date' => $validated['payment_date'],
                'amount' => $amount,
                'payment_method' => $validated['payment_method'],
                'payment_account_id' => $validated['payment_account_id'] ?? $drawer?->payment_account_id,
                'reference_no' => $validated['reference_no'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $this->recalculatePurchaseTotals($po);

            app(AccountingPoster::class)->postPurchasePayment($payment);

            $this->logAudit('created', $po, $payment);

            return $payment;
        }), ['purchase_order_id' => $purchaseOrder->id]);

        if (! $payment->wasRecentlyCreated) {
            return $this->storeResponse($payment, $purchaseOrder->fresh(), true);
        }

        app(\App\Support\NotificationDispatcher::class)->trigger('purchase_payment_paid', $payment->fresh());

        return $this->storeResponse($payment, $purchaseOrder->fresh(), false);
    }

    private function storeResponse(PurchasePayment $payment, PurchaseOrder $purchaseOrder, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => __('Payment recorded successfully.'),
            'replayed' => $replayed,
            'data' => $payment,
            'summary' => $this->summaryPayload($purchaseOrder),
        ], 201);
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder, PurchasePayment $payment): JsonResponse
    {
        if ((int) $payment->purchase_order_id !== (int) $purchaseOrder->id) {
            return response()->json(['message' => __('Payment does not belong to this purchase order.')], 404);
        }

        $validated = $request->validate([
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED'],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(), AccountingPoster::paymentAccountBranchRule($purchaseOrder->branch_id)],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $newAmount = (float) $validated['amount'];
        $oldValues = $payment->getAttributes();

        DB::transaction(function () use ($validated, $purchaseOrder, $payment, $newAmount, $oldValues) {
            // Balance cap under the PO row lock — concurrent payments or
            // receipts must serialize here instead of both passing a stale
            // read and overshooting the receivable.
            $po = PurchaseOrder::whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();
            $grandTotal = PurchaseOrder::receivedValueFor($po->id);
            $otherPaymentsTotal = (float) PurchasePayment::where('purchase_order_id', $po->id)
                ->where('id', '!=', $payment->id)
                ->sum('amount');
            $projectedTotalPaid = $otherPaymentsTotal + $newAmount;

            if ($projectedTotalPaid > $grandTotal + 0.01) {
                $remaining = $grandTotal - $otherPaymentsTotal;
                throw new HttpResponseException(response()->json([
                    'message' => __('Payment amount (:p1) exceeds remaining balance due (:p2).', ['p1' => $newAmount, 'p2' => $remaining]),
                ], 422));
            }

            // Re-gating cash: switching a non-cash payment to cash must go
            // through a drawer; keep the existing drawer link when the actor
            // has none open (permissioned manager editing a teller record).
            $drawer = PosRegister::assertDrawerForCash($validated['payment_method']);

            $payment->update([
                'payment_date' => $validated['payment_date'],
                'amount' => $newAmount,
                'payment_method' => $validated['payment_method'],
                'register_id' => $drawer?->id ?? $payment->register_id,
                'payment_account_id' => $validated['payment_account_id'] ?? $drawer?->payment_account_id,
                'reference_no' => $validated['reference_no'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            $this->recalculatePurchaseTotals($po);

            app(AccountingPoster::class)->postPurchasePayment($payment->fresh());

            $this->logAudit('updated', $po, $payment->fresh(), $oldValues);
        });

        $payment->load(['goodsReceivedNote:id,grn_number', 'creator:id,name']);

        return response()->json([
            'message' => __('Payment updated successfully.'),
            'data' => $payment,
            'summary' => $this->summaryPayload($purchaseOrder->fresh()),
        ]);
    }

    public function destroy(PurchaseOrder $purchaseOrder, PurchasePayment $payment): JsonResponse
    {
        if ((int) $payment->purchase_order_id !== (int) $purchaseOrder->id) {
            return response()->json(['message' => __('Payment does not belong to this purchase order.')], 404);
        }

        DB::transaction(function () use ($purchaseOrder, $payment) {
            // Lock the PO so a concurrent payment/receipt can't interleave
            // with the recalc — and so delete+recalc+void commit together.
            $po = PurchaseOrder::whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();

            $this->logAudit('deleted', $po, $payment, $payment->getAttributes());

            $payment->delete();

            $this->recalculatePurchaseTotals($po);

            app(AccountingPoster::class)->voidSource('purchase_payment', $payment->id, $payment->company_id, 'Purchase payment deleted');
        });

        return response()->json([
            'message' => __('Payment deleted successfully.'),
            'summary' => $this->summaryPayload($purchaseOrder->fresh()),
        ]);
    }

    /**
     * Supplier money leaving the company needs non-repudiation: every
     * payment mutation writes an audit row carrying the full payment
     * snapshot + the PO it settles.
     */
    private function logAudit(string $action, PurchaseOrder $purchaseOrder, PurchasePayment $payment, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $payment->company_id ?? session('current_company_id'),
            'branch_id' => $payment->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'purchases',
            'action' => $action,
            'subject_type' => 'PurchasePayment',
            'subject_id' => $payment->id,
            'subject_name' => $payment->payment_no,
            'description' => "Purchase payment {$payment->payment_no} {$action} on PO {$purchaseOrder->po_number}",
            'old_values' => $oldValues,
            'new_values' => $payment->getAttributes() + [
                'purchase_order_id' => $purchaseOrder->id,
                'po_number' => $purchaseOrder->po_number,
            ],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function recalculatePurchaseTotals(PurchaseOrder $purchaseOrder): void
    {
        $grandTotal = PurchaseOrder::receivedValueFor($purchaseOrder->id);
        $totalPaid = (float) PurchasePayment::where('purchase_order_id', $purchaseOrder->id)->sum('amount');
        $balanceDue = max(0, round($grandTotal - $totalPaid, 4));

        $purchaseOrder->total_paid = $totalPaid;
        $purchaseOrder->balance_due = $balanceDue;
        $purchaseOrder->payment_status = PurchaseOrder::paymentStatusFor($grandTotal, $totalPaid);
        $purchaseOrder->save();
    }

    private function summaryPayload(PurchaseOrder $purchaseOrder): array
    {
        $grandTotal = PurchaseOrder::receivedValueFor($purchaseOrder->id);
        $totalPaid = (float) $purchaseOrder->total_paid;
        $balanceDue = PurchaseOrder::receivedBalanceDueFor($purchaseOrder->id);

        return [
            'grand_total' => $grandTotal,
            'total_paid' => $totalPaid,
            'balance_due' => $balanceDue,
            'payment_status' => PurchaseOrder::paymentStatusFor($grandTotal, $totalPaid),
        ];
    }
}
