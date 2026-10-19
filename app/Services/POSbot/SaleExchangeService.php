<?php

namespace App\Services\POSbot;

use App\Http\Controllers\POSbot\SaleController;
use App\Http\Controllers\POSbot\SalePaymentController;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SalesReturn;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\Idempotent;

/**
 * Composite exchange: return goods against an invoice AND ring up the
 * replacement items, atomically. One failure rolls back the whole swap.
 *
 * Settlement model:
 *   - Return refund R goes to STORE_CREDIT for a named customer (issued on
 *     the return, redeemed on the new sale), or a drawer CASH round-trip
 *     for walk-ins (refund cash out, cash back in for the new items —
 *     drawer nets the difference exactly).
 *   - Even exchange: R == new total → credit covers it, nothing moves.
 *   - Upsell:    new total > R → credit applies first, difference is
 *     collected via settlement_method (or left as balance due).
 *   - Downsell:  new total < R → credit covers the sale; the leftover stays
 *     on the customer's credit balance (or was already handed out as cash
 *     for walk-ins).
 */
class SaleExchangeService
{
    public function __construct(
        private SalesReturnService $returnService,
    ) {}

    /**
     * Runs the whole exchange transaction. Returns the anchor
     * SalesReturn and the replacement sale (null when new_items was
     * empty) — the controller refetches it by key on replays.
     *
     * @return array{0: SalesReturn, 1: ?Sale}
     */
    public function exchange(array $data, ?string $requestKey): array
    {
        return DB::transaction(function () use ($data, $requestKey) {
            $sale = Sale::findOrFail($data['sale_id']);
            $hasCustomer = ! empty($sale->customer_id);

            // Walk-ins can't hold store credit — the refund rides the drawer
            // and the new sale collects it straight back.
            $refundMethod = $data['refund_method']
                ?? ($hasCustomer ? 'STORE_CREDIT' : 'CASH');

            if ($refundMethod === 'STORE_CREDIT' && ! $hasCustomer) {
                throw new \DomainException('Store credit exchanges require a named customer on the sale.');
            }

            // ── Leg 1: the return ────────────────────────────────────
            $salesReturn = $this->returnService->processReturn([
                'client_request_id' => $requestKey,
                'sale_id' => $data['sale_id'],
                'return_date' => $data['return_date'],
                'items' => $data['return_items'],
                'reason' => $data['reason'],
                'notes' => $data['notes'] ?? null,
                'refund_method' => $refundMethod,
                'refund_reference_no' => 'EXCHANGE',
            ]);

            $newSale = null;
            $newItems = $data['new_items'] ?? [];
            if (empty($newItems)) {
                return [$salesReturn, null];
            }

            // ── Leg 2: the replacement sale (delegates to SaleController
            // so stock, tax, WAC, expiry, credit-policy and posting rules
            // are identical to a normal checkout) ─────────────────────
            // Suffixed idempotency keys only exist when the caller sent one —
            // keyless submissions must not share a dedup key across exchanges.
            $suffix = fn (string $s) => $requestKey ? $requestKey . $s : null;
            $salePayload = [
                Idempotent::FIELD => $suffix('-sale'),
                'customer_id' => $data['customer_id'] ?? $sale->customer_id,
                'sale_date' => $data['return_date'],
                'price_type' => $sale->price_type ?? 'retail',
                'status' => 'COMPLETED',
                'branch_id' => $sale->branch_id,
                'notes' => 'Exchange for return ' . $salesReturn->return_number,
                'items' => array_map(fn ($i) => [
                    'product_id' => $i['product_id'],
                    'batch_id' => $i['batch_id'] ?? null,
                    'quantity' => $i['quantity'],
                    'unit_price' => $i['unit_price'],
                    'discount_type' => $i['discount_type'] ?? 'NONE',
                    'discount_value' => $i['discount_value'] ?? 0,
                    'tax_rate_id' => $i['tax_rate_id'] ?? null,
                ], $newItems),
                'payment' => ['enabled' => false],
            ];

            $saleResponse = app(SaleController::class)->store(
                Request::create('http://localhost/api/sales', 'POST', $salePayload)
            );
            if ($saleResponse->getStatusCode() !== 201) {
                throw new HttpResponseException($saleResponse);
            }

            $newSaleId = $saleResponse->getData(true)['data']['id'] ?? null;
            $newSale = Sale::findOrFail($newSaleId);

            // ── Leg 3: settle the new sale from the return credit ────
            $refund = (float) $salesReturn->refund_amount;
            $creditApplied = min($refund, (float) $newSale->grand_total);

            if ($creditApplied > 0.0001) {
                // The credit side rides the same channel the refund used:
                // held-balance redemption for store credit, cash back in
                // for walk-ins (the refund cash never physically leaves).
                $creditMethod = $refundMethod === 'STORE_CREDIT' ? 'STORE_CREDIT' : 'CASH';
                $this->recordPayment($newSale, [
                    Idempotent::FIELD => $suffix('-credit'),
                    'payment_date' => $data['return_date'],
                    'amount' => $creditApplied,
                    'payment_method' => $creditMethod,
                    'reference_no' => 'Exch ' . $salesReturn->return_number,
                ]);
            }

            // Upsell: difference collected via the chosen tender (or the
            // sale stays on credit when no settlement method was sent).
            $newSale = $newSale->fresh();
            $difference = round((float) $newSale->balance_due, 4);

            if ($difference > 0.0001 && ! empty($data['settlement_method'])) {
                $this->recordPayment($newSale, [
                    Idempotent::FIELD => $suffix('-settle'),
                    'payment_date' => $data['return_date'],
                    'amount' => $difference,
                    'payment_method' => $data['settlement_method'],
                    'payment_account_id' => $data['settlement_account_id'] ?? null,
                    'reference_no' => $data['settlement_reference_no'] ?? null,
                ]);
            }

            return [$salesReturn, $newSale->fresh()];
        });
    }

    /** Reuse the real payment endpoint — drawer checks, posting, audit. */
    private function recordPayment(Sale $sale, array $payload): void
    {
        $response = app(SalePaymentController::class)->store(
            Request::create("http://localhost/api/sales/{$sale->id}/payments", 'POST', $payload),
            $sale->fresh()
        );
        if ($response->getStatusCode() !== 201) {
            throw new HttpResponseException($response);
        }
    }
}
