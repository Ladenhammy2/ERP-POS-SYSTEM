<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalesReturn;
use App\Services\POSbot\SaleExchangeService;
use App\Support\Idempotent;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SaleExchangeController extends Controller
{
    public function __construct(
        protected SaleExchangeService $exchangeService,
    ) {}

    /**
     * Composite exchange endpoint — return items against an invoice and
     * ring up replacements in one atomic transaction. The sales_return row
     * anchors idempotency; the new sale and its payments carry suffixed
     * client_request_id keys so a replay returns the same documents.
     */
    public function store(Request $request): JsonResponse
    {
        if ($existing = Idempotent::existing(SalesReturn::class, $request)) {
            return $this->exchangeResponse($existing, $this->replacementSale($request), true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'sale_id' => ['required', \App\Support\TenantRule::exists('sales')],
            'return_date' => ['required', 'date'],
            'reason' => ['required', 'in:CUSTOMER_RETURN,DAMAGED,WRONG_PRODUCT,DEFECTIVE,WRONG_SIZE,OTHER'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'customer_id' => ['nullable', \App\Support\TenantRule::existsForBranch('customers')],
            'return_items' => ['required', 'array', 'min:1'],
            'return_items.*.sale_item_id' => ['required', \App\Support\TenantRule::existsForParent('sale_items', 'sales', 'sale_id')],
            'return_items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'return_items.*.condition' => ['required', 'in:RESALABLE,DAMAGED,DEFECTIVE,EXPIRED,OTHER'],
            'new_items' => ['nullable', 'array', 'max:500'],
            'new_items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'new_items.*.batch_id' => ['nullable', \App\Support\TenantRule::exists('product_batches')],
            'new_items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'new_items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'new_items.*.discount_type' => ['nullable', 'in:NONE,FIXED,PERCENTAGE'],
            'new_items.*.discount_value' => ['nullable', 'numeric', 'min:0'],
            'new_items.*.tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
            // Defaults: STORE_CREDIT for named customers, CASH for walk-ins.
            'refund_method' => ['nullable', Rule::in(['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED', 'STORE_CREDIT'])],
            'settlement_method' => ['nullable', Rule::in(['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED', 'STORE_CREDIT'])],
            'settlement_account_id' => ['nullable', \App\Support\AccountingPoster::paymentAccountRule()],
            'settlement_reference_no' => ['nullable', 'string', 'max:255'],
        ]);

        // Settlement money lands on the original sale's branch — the
        // account must match it or be company-level.
        $subjectBranch = \App\Models\POSbot\Sale::whereKey((int) $validated['sale_id'])->value('branch_id');
        \App\Support\AccountingPoster::assertPaymentAccountForBranch(
            $validated['settlement_account_id'] ?? null,
            $subjectBranch === null ? null : (int) $subjectBranch
        );

        \App\Support\BackdatePolicy::assert($validated['return_date'], 'return date');
        \App\Support\TenantRule::assertActive('products', array_column($validated['new_items'] ?? [], 'product_id'));

        $newSale = null;
        try {
            // The run closure must return the anchor model — the tuple's
            // second element is captured by reference for the response.
            $salesReturn = Idempotent::run(
                $request,
                SalesReturn::class,
                function () use ($validated, $request, &$newSale) {
                    [$salesReturn, $newSale] = $this->exchangeService->exchange(
                        $validated,
                        Idempotent::key($request)
                    );
                    return $salesReturn;
                }
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // A duplicate-key race returns the winner's return — its sale is
        // refetched by the suffixed key instead of the reference capture.
        $newSale ??= $this->replacementSale($request);

        return $this->exchangeResponse($salesReturn, $newSale, false);
    }

    private function replacementSale(Request $request): ?Sale
    {
        $key = Idempotent::key($request);
        return $key ? Sale::where(Idempotent::FIELD, $key . '-sale')->first() : null;
    }

    private function exchangeResponse(SalesReturn $salesReturn, ?Sale $newSale, bool $replayed): JsonResponse
    {
        $salesReturn->loadMissing(['items.product:id,name,sku', 'refund']);
        $newSale?->loadMissing(['items.product:id,name,sku', 'payments']);

        $refund = (float) $salesReturn->refund_amount;
        $newTotal = $newSale ? (float) $newSale->grand_total : 0;
        $applied = $newSale ? min($refund, $newTotal) : 0;
        $difference = $newSale ? round($newTotal - $applied, 4) : 0;
        $leftoverCredit = $newSale ? round($refund - $applied, 4) : 0;

        return response()->json([
            'message' => __('Exchange processed successfully.'),
            'replayed' => $replayed,
            'data' => [
                'sales_return' => $salesReturn,
                'new_sale' => $newSale,
                'exchange' => [
                    'return_total' => (float) $salesReturn->return_total,
                    'refund_amount' => $refund,
                    'new_sale_total' => $newSale ? (float) $newSale->grand_total : 0,
                    'credit_applied' => $applied,
                    'difference' => $difference,
                    'leftover_credit' => $leftoverCredit,
                    'outcome' => ! $newSale ? 'return_only'
                        : ($leftoverCredit > 0.0001 ? 'downsell'
                        : ($difference > 0.0001 ? 'upsell' : 'even')),
                    'customer_credit_balance' => $salesReturn->customer
                        ? (float) $salesReturn->customer->credit_balance : null,
                ],
            ],
        ], 201);
    }
}
