<?php

namespace App\Services\POSbot;

use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalesReturn;
use App\Models\POSbot\SalesReturnItem;
use App\Models\POSbot\SaleRefund;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\StockMovement;
use App\Models\POSbot\Customer;
use App\Models\HRMbot\AuditLog;
use App\Support\AccountingPoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;

class SalesReturnService
{
    public function __construct(
        protected WeightedAverageCostService $wacService,
    ) {}
    /**
     * Process a sales return against an original sale.
     *
     * Financial decision engine:
     *   netSale = originalSaleTotal - returnAmount
     *   customerPosition = netSale - originalPaid
     *   > 0 → customer owes (newDue = customerPosition, refund = 0)
     *   = 0 → settled (newDue = 0, refund = 0)
     *   < 0 → overpaid (newDue = 0, refund = abs(customerPosition))
     */
    public function processReturn(array $data): SalesReturn
    {
        $sale = Sale::with(['items.product', 'items.batch', 'customer'])
            ->findOrFail($data['sale_id']);

        if (!in_array($sale->status, ['COMPLETED', 'PARTIALLY_RETURNED'], true)) {
            throw new \DomainException(
                "Only COMPLETED or PARTIALLY_RETURNED sales can be returned. Current status: {$sale->status}"
            );
        }

        $returnDate = $data['return_date'];
        $reason = $data['reason'] ?? 'CUSTOMER_RETURN';
        $notes = $data['notes'] ?? null;
        $refundMethod = $data['refund_method'] ?? null;
        $refundAccountId = $data['payment_account_id'] ?? null;
        $refundReferenceNo = $data['refund_reference_no'] ?? null;
        // The restock/refund lands where the sale deducted — a company-level
        // (NULL) sale restores to company stock, never the actor's pin.
        $branchId = $sale->branch_id === null ? null : (int) $sale->branch_id;
        $customerId = $sale->customer_id;
        $customerName = $sale->customer?->name ?? 'Walk-in Customer';

        /** @var SalesReturn|null */
        $salesReturn = null;

        DB::transaction(function () use (
            $sale, $data, $returnDate, $reason, $notes,
            $refundMethod, $refundReferenceNo, $refundAccountId, $branchId,
            $customerId, $customerName, &$salesReturn
        ) {
            // The decision engine reads amount_paid/grand_total — lock the
            // sale row so a concurrent payment, return, or edit cannot race
            // the computation. (item rows are locked below; this locks the
            // header they all recompute from.)
            $lockedSale = Sale::lockForUpdate()->findOrFail($sale->id);

            // --- 1. Validate returnable quantities with row locking ---
            $returnItems = [];
            $grossSubtotal = 0;
            $discountTotal = 0;
            $netSubtotal = 0;
            $taxTotal = 0;
            $returnTotal = 0;

            foreach ($data['items'] as $item) {
                $originalItem = SaleItem::lockForUpdate()->find($item['sale_item_id']);

                if (!$originalItem || (int) $originalItem->sale_id !== (int) $sale->id) {
                    throw new \DomainException('Return item does not belong to the specified sale.');
                }

                $returnQty = (float) $item['quantity'];
                if ($returnQty <= 0) {
                    continue;
                }

                // Already returned for this sale item (only COMPLETED returns)
                $alreadyReturned = (float) SalesReturnItem::query()
                    ->where('original_sale_item_id', $originalItem->id)
                    ->whereHas('salesReturn', function ($q) {
                        $q->where('status', 'COMPLETED');
                    })
                    ->sum('quantity');

                $originalQty = (float) $originalItem->quantity;
                $returnable = $originalQty - $alreadyReturned;

                if ($returnQty > $returnable + 0.0001) {
                    $productName = $originalItem->product?->name ?? "Product #{$originalItem->product_id}";
                    throw new \DomainException(
                        "Cannot return {$returnQty} units of {$productName}. "
                        . "Original: {$originalQty}, already returned: {$alreadyReturned}, returnable: {$returnable}."
                    );
                }

                // --- 2. Recalculate line totals from original sale item's pricing ---
                $unitPrice = (float) $originalItem->unit_price;
                $unitCost = (float) $originalItem->unit_cost;
                $grossBase = $returnQty * $unitPrice;

                $discountAmount = $this->calculateDiscountAmount(
                    $grossBase,
                    $originalItem->discount_type,
                    (float) $originalItem->discount_value
                );

                // Loyalty & Promotions engine discounts stored on the
                // original line: promotion_discount_amount (line/basket
                // promos) and allocated_order_discount (order-level promos
                // + loyalty points redemption). Prorate by returned qty so
                // the refund mirrors what was actually collected — skipping
                // these over-refunds every engine-priced sale.
                $qtyRatio = $originalQty > 0.0001 ? ($returnQty / $originalQty) : 0.0;
                $promoDiscShare = round((float) $originalItem->promotion_discount_amount * $qtyRatio, 4);
                $engineDiscShare = round((float) $originalItem->allocated_order_discount * $qtyRatio, 4);

                // The original line's stored snapshot reveals whether its tax
                // was inclusive (net_base below the taxable base) — prorate
                // with the same treatment so returned tax matches what was
                // actually collected.
                $taxableBase = $grossBase - $discountAmount - $promoDiscShare - $engineDiscShare;
                $originalTaxableBase = ($originalQty * $unitPrice)
                    - (float) $originalItem->discount_amount
                    - (float) $originalItem->allocated_order_discount;
                $wasInclusive = (float) $originalItem->net_base < $originalTaxableBase - 0.0001;
                $taxRate = (float) $originalItem->tax_rate;
                $line = \App\Support\TaxResolver::computeLine(
                    $taxableBase,
                    $taxRate,
                    $wasInclusive ? 'inclusive' : 'exclusive'
                );
                $netBase = $line['net_base'];
                $taxAmount = $line['tax_amount'];
                $lineTotal = $line['line_total'];

                $returnItems[] = [
                    'original_sale_item' => $originalItem,
                    'quantity' => $returnQty,
                    'unit_price' => $unitPrice,
                    'unit_cost' => $unitCost,
                    'discount_type' => $originalItem->discount_type,
                    'discount_value' => (float) $originalItem->discount_value,
                    'discount_amount' => round($discountAmount + $promoDiscShare, 4),
                    'engine_discount_share' => $engineDiscShare,
                    'tax_rate' => $taxRate,
                    'tax_rate_id' => $originalItem->tax_rate_id,
                    'tax_amount' => $taxAmount,
                    'net_base' => $netBase,
                    'line_total' => $lineTotal,
                    'condition' => $item['condition'] ?? 'RESALABLE',
                ];

                $grossSubtotal += $grossBase;
                $discountTotal += $discountAmount + $promoDiscShare;
                $netSubtotal += $netBase;
                $taxTotal += $taxAmount;
                $returnTotal += $lineTotal;
            }

            if (empty($returnItems)) {
                throw new \DomainException('At least one item with quantity > 0 is required.');
            }

            // --- 2b. Apportion invoice-level discount & order tax ---
            // grand_total = Σ line_total − invoice_discount + order_tax +
            // shipping. A returned line must reverse its *share* of the
            // first two — weighted by that line's slice of the invoice's
            // line totals. Shipping is never returned (consumed service).
            // The residual after rounding lands on the last line so a full
            // coverage return sums exactly to the invoice-level amounts.
            $invoiceLineTotal = max(0.0001, (float) $lockedSale->items->sum(fn ($i) => (float) $i->line_total));
            $invoiceDiscount = (float) $lockedSale->invoice_discount_amount;
            $orderTax = (float) $lockedSale->order_tax_amount;
            $invoiceDiscountTotal = 0;
            $orderTaxTotal = 0;

            $engineDiscTotal = round(array_sum(array_column($returnItems, 'engine_discount_share')), 4);

            if ($invoiceDiscount > 0 || $orderTax > 0 || $engineDiscTotal > 0) {
                $returnedWeight = array_sum(array_column($returnItems, 'line_total'));
                $discountTarget = round($invoiceDiscount * $returnedWeight / $invoiceLineTotal, 4);
                $orderTaxTarget = round($orderTax * $returnedWeight / $invoiceLineTotal, 4);
                $discountAllocated = 0;
                $orderTaxAllocated = 0;
                $lastIdx = count($returnItems) - 1;

                foreach ($returnItems as $idx => &$ri) {
                    $weight = $ri['line_total'] / $invoiceLineTotal;
                    $manualInvoiceShare = $idx === $lastIdx
                        ? round($discountTarget - $discountAllocated, 4)
                        : round($invoiceDiscount * $weight, 4);
                    // Order-level bucket reports manual invoice share plus
                    // the engine's allocated order/loyalty share — the
                    // engine share already left net_base via the taxable
                    // base, so only the manual share subtracts here.
                    $ri['invoice_discount_share'] = round($manualInvoiceShare + ($ri['engine_discount_share'] ?? 0), 4);
                    $ri['order_tax_share'] = $idx === $lastIdx
                        ? round($orderTaxTarget - $orderTaxAllocated, 4)
                        : round($orderTax * $weight, 4);
                    $discountAllocated += $manualInvoiceShare;
                    $orderTaxAllocated += $ri['order_tax_share'];

                    $ri['net_base'] = round($ri['net_base'] - $manualInvoiceShare, 4);
                    $ri['tax_amount'] = round($ri['tax_amount'] + $ri['order_tax_share'], 4);
                    $ri['line_total'] = round($ri['net_base'] + $ri['tax_amount'], 4);
                }
                unset($ri);

                $invoiceDiscountTotal = round($discountAllocated + $engineDiscTotal, 4);
                $orderTaxTotal = round($orderTaxAllocated, 4);
                $netSubtotal = round(array_sum(array_column($returnItems, 'net_base')), 4);
                $taxTotal = round(array_sum(array_column($returnItems, 'tax_amount')), 4);
                $returnTotal = round($netSubtotal + $taxTotal, 4);
            } else {
                foreach ($returnItems as &$ri) {
                    $ri['invoice_discount_share'] = 0;
                    $ri['order_tax_share'] = 0;
                }
                unset($ri);
            }

            // Status can have changed between the pre-check and the lock
            // (concurrent return, void, or revert) — re-validate under lock.
            if (!in_array($lockedSale->status, ['COMPLETED', 'PARTIALLY_RETURNED'], true)) {
                throw new \DomainException(
                    "Only COMPLETED or PARTIALLY_RETURNED sales can be returned. Current status: {$lockedSale->status}"
                );
            }

            // --- 3. Financial decision engine ---
            $originalSaleTotal = (float) $lockedSale->grand_total;
            $originalPaid = (float) $lockedSale->amount_paid;

            $netSale = $originalSaleTotal - $returnTotal;
            $customerPosition = $netSale - $originalPaid;

            if ($customerPosition > 0.0001) {
                $newDue = $customerPosition;
                $refund = 0;
            } elseif (abs($customerPosition) <= 0.0001) {
                $newDue = 0;
                $refund = 0;
            } else {
                $newDue = 0;
                $refund = abs($customerPosition);
            }

            // Store credit needs a customer to hold it — a walk-in has no
            // credit balance to deposit into.
            if ($refund > 0 && $refundMethod === 'STORE_CREDIT' && ! $customerId) {
                throw new \DomainException('Store credit refunds require a named customer on the sale.');
            }

            // Cash refunds leave the currently open drawer — required, not
            // optional: a cash refund with no open register is money leaving
            // a till no Z-report will ever count. Store credit is not cash.
            $effectiveMethod = $refund > 0 ? ($refundMethod ?? 'CASH') : null;
            $activeRegister = $effectiveMethod !== null
                ? \App\Models\POSbot\PosRegister::assertDrawerForCash($effectiveMethod)
                : null;
            $effectiveRefundAccountId = $effectiveMethod === 'STORE_CREDIT'
                ? null
                : ($refundAccountId ?? $activeRegister?->payment_account_id);

            // CASH leaves the drawer immediately; store credit settles as a
            // liability the moment it is issued. Bank/cheque/mobile refunds
            // sit PENDING in Refunds Payable until marked paid.
            $refundStatus = in_array($effectiveMethod, ['CASH', 'CASH_UNLINKED', 'STORE_CREDIT'], true)
                ? 'PAID'
                : 'PENDING';

            // --- 4. Create the SalesReturn header ---
            $salesReturn = SalesReturn::create([
                'client_request_id' => $data['client_request_id'] ?? null,
                'company_id' => $sale->company_id,
                'branch_id' => $sale->branch_id,
                'return_number' => SalesReturn::generateReturnNo(),
                'original_sale_id' => $sale->id,
                'customer_id' => $customerId,
                'return_date' => $returnDate,
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'invoice_discount_total' => $invoiceDiscountTotal,
                'net_subtotal' => $netSubtotal,
                'tax_total' => $taxTotal,
                'order_tax_total' => $orderTaxTotal,
                'return_total' => $returnTotal,
                'refund_amount' => $refund,
                'refund_method' => $effectiveMethod,
                'payment_account_id' => $refund > 0 ? $effectiveRefundAccountId : null,
                'refund_reference_no' => $refund > 0 ? $refundReferenceNo : null,
                'new_due' => $newDue,
                'reason' => $reason,
                'status' => 'COMPLETED',
                'notes' => $notes,
                'created_by' => Auth::id(),
            ]);

            // --- 5. Create SalesReturnItem records + handle inventory ---
            foreach ($returnItems as $ri) {
                /** @var SaleItem $originalItem */
                $originalItem = $ri['original_sale_item'];
                $product = $originalItem->product;

                SalesReturnItem::create([
                    'sales_return_id' => $salesReturn->id,
                    'original_sale_item_id' => $originalItem->id,
                    'product_id' => $originalItem->product_id,
                    'batch_id' => $originalItem->batch_id,
                    'quantity' => $ri['quantity'],
                    'unit_price' => $ri['unit_price'],
                    'unit_cost' => $ri['unit_cost'],
                    'discount_type' => $ri['discount_type'],
                    'discount_value' => $ri['discount_value'],
                    'discount_amount' => $ri['discount_amount'],
                    'invoice_discount_share' => $ri['invoice_discount_share'],
                    'tax_rate' => $ri['tax_rate'],
                    'tax_rate_id' => $ri['tax_rate_id'],
                    'tax_amount' => $ri['tax_amount'],
                    'order_tax_share' => $ri['order_tax_share'],
                    'net_base' => $ri['net_base'],
                    'line_total' => $ri['line_total'],
                    'return_condition' => $ri['condition'],
                ]);

                // --- Inventory handling ---
                if (!$product || !$product->track_stock) {
                    continue;
                }

                $condition = $ri['condition'];
                $qty = $ri['quantity'];

                if ($condition === 'RESALABLE') {
                    // Restore batch stock pro-rata across the lots that
                    // actually supplied the line — a return of a line that
                    // drew 10×A + 10×B re-enters both lots, not all into A.
                    // Legacy items (no splits) restore to batch_id whole.
                    // Atomic increments — a concurrent FEFO decrement on the
                    // same lot can't lose the restock (or vice versa).
                    foreach (\App\Models\POSbot\SaleItemBatch::proportionalAllocations($originalItem, $qty) as $alloc) {
                        $batch = ProductBatch::find($alloc['batch_id']);
                        if ($batch) {
                            $batch->addQuantity($alloc['quantity']);
                        }
                    }

                    // Recalculate WAC BEFORE addQuantity (so it reads pre-return stock).
                    // Returned items re-enter inventory at their original unit_cost.
                    $this->wacService->applyReceipt(
                        $originalItem->product_id,
                        $qty,
                        $ri['unit_cost']
                    );

                    // Restore master stock
                    $masterStock = MasterProductStock::getOrCreateForProduct($originalItem->product_id, $branchId);
                    $originalStockQty = (float) $masterStock->quantity;
                    $masterStock->addQuantity($qty);

                    StockMovement::log([
                        'product_id' => $originalItem->product_id,
                        'batch_id' => $originalItem->batch_id,
                        'branch_id' => $branchId,
                        'movement_type' => 'SALES_RETURN',
                        'reference_no' => $salesReturn->return_number,
                        'reference_type' => 'SALES_RETURN',
                        'party_name' => $customerName,
                        'original_qty' => $originalStockQty,
                        'quantity_delta' => $qty,
                        'new_qty' => (float) $masterStock->quantity,
                        'unit_cost' => $ri['unit_cost'],
                        'notes' => "Sales Return: {$salesReturn->return_number} (Invoice: {$sale->invoice_no})",
                    ]);
                } else {
                    // Damaged/defective/expired — write off, no stock restored
                    StockMovement::log([
                        'product_id' => $originalItem->product_id,
                        'batch_id' => $originalItem->batch_id,
                        'branch_id' => $branchId,
                        'movement_type' => 'SALES_RETURN_DAMAGED',
                        'reference_no' => $salesReturn->return_number,
                        'reference_type' => 'SALES_RETURN',
                        'party_name' => $customerName,
                        'original_qty' => 0,
                        'quantity_delta' => 0,
                        'new_qty' => 0,
                        'unit_cost' => $ri['unit_cost'],
                        'notes' => "Damaged/Defective return ({$condition}): {$salesReturn->return_number} (Invoice: {$sale->invoice_no}) — stock not restored",
                    ]);
                }
            }

            // --- 6. Create refund if required ---
            if ($refund > 0) {
                $refundRow = SaleRefund::create([
                    'company_id' => $sale->company_id,
                    'branch_id' => $sale->branch_id,
                    'refund_no' => SaleRefund::generateRefundNo(),
                    'sales_return_id' => $salesReturn->id,
                    'original_sale_id' => $sale->id,
                    'register_id' => $activeRegister?->id,
                    'customer_id' => $customerId,
                    'refund_date' => $returnDate,
                    'amount' => $refund,
                    'status' => $refundStatus,
                    'paid_at' => $refundStatus === 'PAID' ? now() : null,
                    'payment_method' => $effectiveMethod,
                    'payment_account_id' => $effectiveRefundAccountId,
                    'reference_no' => $refundReferenceNo,
                    'notes' => $notes,
                    'created_by' => Auth::id(),
                ]);

                // Store credit: the refund is settled by issuing credit the
                // customer redeems later — ledger-side the return journal
                // credits Customer Deposits via tender.store_credit.
                if ($effectiveMethod === 'STORE_CREDIT') {
                    app(CustomerCreditService::class)->issue(
                        Customer::findOrFail($customerId),
                        $refund,
                        'sale_refund',
                        $refundRow->id,
                        "Store credit issued from {$salesReturn->return_number}",
                        $branchId
                    );
                }
            }

            // --- 7. Update original sale total_returned_amount, amount_paid, balance_due, payment_status ---
            $newTotalReturned = (float) $lockedSale->total_returned_amount + $returnTotal;

            // A refund reduces the effective amount paid (money returned to customer)
            $newAmountPaid = max(0, $originalPaid - $refund);

            // New balance_due = net sale total (after returns) - amount still paid
            $effectiveTotal = (float) $lockedSale->grand_total - $newTotalReturned;
            $newBalanceDue = max(0, round($effectiveTotal - $newAmountPaid, 4));

            if ($newAmountPaid <= 0) {
                $newPaymentStatus = 'UNPAID';
            } elseif ($newAmountPaid >= $effectiveTotal - 0.0001) {
                $newPaymentStatus = 'PAID';
            } else {
                $newPaymentStatus = 'PARTIALLY_PAID';
            }

            // Return lifecycle on the sale itself: COMPLETED →
            // PARTIALLY_RETURNED → FULLY_RETURNED once the returned total
            // covers the refundable value — grand_total less shipping,
            // which is a consumed service and never returns.
            $refundableTotal = (float) $lockedSale->grand_total - (float) $lockedSale->shipping_charges;
            $newSaleStatus = $newTotalReturned >= $refundableTotal - 0.0001
                ? 'FULLY_RETURNED'
                : 'PARTIALLY_RETURNED';

            $lockedSale->update([
                'total_returned_amount' => $newTotalReturned,
                'amount_paid' => $newAmountPaid,
                'balance_due' => $newBalanceDue,
                'payment_status' => $newPaymentStatus,
                'status' => $newSaleStatus,
            ]);

            // Loyalty points reversal & restoral (plug-and-play)
            if (app()->bound('loyalty.service') && $lockedSale->customer_id) {
                $origNet = (float) $lockedSale->net_subtotal;
                $returnedNetRatio = $origNet > 0.0001 ? ((float) $salesReturn->net_subtotal / $origNet) : 0.0;
                $origDisc = (float) $lockedSale->discount_total + (float) $lockedSale->invoice_discount_amount;
                $returnedDisc = (float) $salesReturn->discount_total + (float) $salesReturn->invoice_discount_total;
                $returnedDiscRatio = $origDisc > 0.0001 ? ($returnedDisc / $origDisc) : 0.0;

                app('loyalty.service')->reverseReturn($lockedSale, $salesReturn, $returnedNetRatio, $returnedDiscRatio);
            }

            // --- 8. Audit log ---
            AuditLog::create([
                'company_id' => $sale->company_id,
                'branch_id' => $sale->branch_id,
                'user_id' => Auth::id(),
                'module' => 'sales_return',
                'action' => 'created',
                'subject_type' => 'SalesReturn',
                'subject_id' => $salesReturn->id,
                'subject_name' => $salesReturn->return_number,
                'description' => "Sales return {$salesReturn->return_number} created for invoice {$sale->invoice_no}. Return total: {$returnTotal}, Refund: {$refund}, New due: {$newDue}.",
            ]);

            // --- 9. Accounting journal ---
            app(AccountingPoster::class)->postSalesReturn($salesReturn->fresh());
        });

        return $salesReturn->load(['items.product', 'items.batch', 'originalSale', 'customer', 'refund', 'creator']);
    }

    /**
     * Get returnable quantities for each sale item of a sale.
     */
    public function getReturnableQuantities(Sale $sale): array
    {
        $sale->load(['items.product:id,name,sku,barcode,track_stock', 'items.batch:id,batch_number']);

        $result = [];

        foreach ($sale->items as $item) {
            $alreadyReturned = (float) SalesReturnItem::query()
                ->where('original_sale_item_id', $item->id)
                ->whereHas('salesReturn', function ($q) {
                    $q->where('status', 'COMPLETED');
                })
                ->sum('quantity');

            $originalQty = (float) $item->quantity;
            $returnable = $originalQty - $alreadyReturned;

            // Was this line's tax inclusive? Same detection as processReturn —
            // the frontend uses it to preview identical totals.
            $originalTaxableBase = ($originalQty * (float) $item->unit_price) - (float) $item->discount_amount;

            $result[] = [
                'sale_item_id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product?->name,
                'sku' => $item->product?->sku,
                'batch_id' => $item->batch_id,
                'batch_number' => $item->batch?->batch_number,
                'original_qty' => $originalQty,
                'already_returned' => $alreadyReturned,
                'returnable' => max(0, $returnable),
                'unit_price' => (float) $item->unit_price,
                'unit_cost' => (float) $item->unit_cost,
                'discount_type' => $item->discount_type,
                'discount_value' => (float) $item->discount_value,
                'tax_rate' => (float) $item->tax_rate,
                'tax_inclusive' => (float) $item->net_base < $originalTaxableBase - 0.0001,
                // Full-line total — the allocation weight base for the
                // invoice-level discount / order-tax shares the frontend
                // mirrors in its preview.
                'line_total' => (float) $item->line_total,
            ];
        }

        return $result;
    }

    /**
     * Cancel a completed sales return — reverse inventory, reverse refund,
     * and recalculate the original sale's status.
     */
    public function cancelReturn(SalesReturn $salesReturn): SalesReturn
    {
        if ($salesReturn->status !== 'COMPLETED') {
            throw new \DomainException('Only completed returns can be cancelled.');
        }

        $sale = $salesReturn->originalSale;
        // Cancellation reverses stock at the sale's branch verbatim —
        // a NULL-branch sale restores company stock, not the session's.
        $branchId = $sale->branch_id === null ? null : (int) $sale->branch_id;
        $customerName = $sale->customer?->name ?? 'Walk-in Customer';
        $returnTotal = (float) $salesReturn->return_total;
        $refundAmount = (float) $salesReturn->refund_amount;

        DB::transaction(function () use ($salesReturn, $sale, $branchId, $customerName, $returnTotal, $refundAmount) {
            // Two concurrent cancels must not reverse the same stock/refund twice.
            \App\Support\StateLock::assert($salesReturn, 'COMPLETED', 'Only completed returns can be cancelled.');

            // Lock the sale header before recomputing its totals — same
            // serialization point processReturn uses.
            $lockedSale = Sale::lockForUpdate()->findOrFail($sale->id);

            // --- 1. Reverse inventory for each return item ---
            foreach ($salesReturn->items as $item) {
                $product = $item->product;
                if (!$product || !$product->track_stock) {
                    continue;
                }

                if ($item->return_condition === 'RESALABLE') {
                    $qty = (float) $item->quantity;

                    // Reverse batch stock — same pro-rata lots the restock
                    // restored into (recomputed from the original line's
                    // splits; deterministic, no extra state needed). Guarded
                    // decrement: units restocked then re-sold can't leave the
                    // lot again, so a shortfall there is NOT double-counted —
                    // the un-takeable remainder falls back to the master-only
                    // reversal below (the units did physically leave).
                    $originalItem = $item->originalSaleItem;
                    $allocs = $originalItem
                        ? \App\Models\POSbot\SaleItemBatch::proportionalAllocations($originalItem, $qty)
                        : ($item->batch_id ? [['batch_id' => $item->batch_id, 'quantity' => $qty]] : []);
                    foreach ($allocs as $alloc) {
                        $batch = ProductBatch::find($alloc['batch_id']);
                        if ($batch) {
                            // Take what the lot still holds; never negative —
                            // the shortfall physically left via a later sale.
                            $take = min((float) $batch->current_quantity, $alloc['quantity']);
                            if ($take > 0.0001) {
                                $batch->subtractQuantityIfAvailable($take);
                            }
                        }
                    }

                    // Reverse master stock
                    $masterStock = MasterProductStock::getOrCreateForProduct($item->product_id, $branchId);
                    $originalStockQty = (float) $masterStock->quantity;
                    $masterStock->subtractQuantity($qty);

                    // Reverse the WAC AFTER subtractQuantity (reads post-subtraction stock).
                    // Backs out the returned items at their original unit_cost.
                    $this->wacService->reverseReceipt(
                        $item->product_id,
                        $qty,
                        (float) $item->unit_cost
                    );

                    StockMovement::log([
                        'product_id' => $item->product_id,
                        'batch_id' => $item->batch_id,
                        'branch_id' => $branchId,
                        'movement_type' => 'SALES_RETURN_REVERSAL',
                        'reference_no' => $salesReturn->return_number,
                        'reference_type' => 'SALES_RETURN_CANCEL',
                        'party_name' => $customerName,
                        'original_qty' => $originalStockQty,
                        'quantity_delta' => -$qty,
                        'new_qty' => (float) $masterStock->quantity,
                        'unit_cost' => (float) $item->unit_cost,
                        'notes' => "Sales return cancellation: {$salesReturn->return_number}",
                    ]);
                }
            }

            // --- 2. Delete the refund record ---
            if ($salesReturn->refund) {
                $refund = $salesReturn->refund;

                // A settled non-cash refund already posted its payout journal
                // (Refunds Payable → tender) — deleting it would orphan that
                // journal. Cash/store-credit refunds never have a separate
                // settlement entry; PENDING ones just haven't been paid.
                if ($refund->status === 'PAID'
                    && ! in_array($refund->payment_method, ['CASH', 'CASH_UNLINKED', 'STORE_CREDIT'], true)) {
                    throw new \DomainException(
                        'Cannot cancel this return: its refund has already been paid out.'
                    );
                }

                // Store credit issued on this return must be revoked — but
                // only if the customer still holds it. Credit already spent
                // is real money out the door; blocking keeps both honest.
                if ($salesReturn->refund->payment_method === 'STORE_CREDIT') {
                    $customer = $salesReturn->customer;
                    if ($customer) {
                        $lockedCustomer = Customer::lockForUpdate()->findOrFail($customer->id);
                        if ((float) $lockedCustomer->credit_balance < $refundAmount - 0.0001) {
                            throw new \DomainException(
                                'Cannot cancel this return: the store credit it issued has already been redeemed.'
                            );
                        }
                        $lockedCustomer->credit_balance = (float) $lockedCustomer->credit_balance - $refundAmount;
                        $lockedCustomer->save();

                        \App\Models\POSbot\CustomerCreditTransaction::create([
                            'company_id' => $salesReturn->company_id,
                            'branch_id' => $salesReturn->branch_id,
                            'customer_id' => $lockedCustomer->id,
                            'type' => 'ADJUST',
                            'amount' => $refundAmount,
                            'balance_after' => (float) $lockedCustomer->credit_balance,
                            'source_type' => 'sales_return_cancel',
                            'source_id' => $salesReturn->id,
                            'notes' => "Store credit revoked — {$salesReturn->return_number} cancelled",
                            'created_by' => Auth::id(),
                        ]);
                    }
                }

                $salesReturn->refund->delete();
            }

            // --- 3. Recalculate sale total_returned_amount, amount_paid, balance_due, payment_status ---
            $newTotalReturned = (float) $lockedSale->total_returned_amount - $returnTotal;

            // Refund is reversed — the refunded amount is restored to amount_paid
            $newAmountPaid = (float) $lockedSale->amount_paid + $refundAmount;

            $effectiveTotal = (float) $lockedSale->grand_total - $newTotalReturned;
            $newBalanceDue = max(0, round($effectiveTotal - $newAmountPaid, 4));

            if ($newAmountPaid <= 0) {
                $newPaymentStatus = 'UNPAID';
            } elseif ($newAmountPaid >= $effectiveTotal - 0.0001) {
                $newPaymentStatus = 'PAID';
            } else {
                $newPaymentStatus = 'PARTIALLY_PAID';
            }

            // Cancelling a return walks the sale back: nothing returned →
            // COMPLETED, something still returned → PARTIALLY_RETURNED —
            // full coverage measures against the refundable total
            // (grand_total less never-returned shipping).
            $refundableTotal = (float) $lockedSale->grand_total - (float) $lockedSale->shipping_charges;
            $newSaleStatus = $newTotalReturned <= 0.0001
                ? 'COMPLETED'
                : ($newTotalReturned >= $refundableTotal - 0.0001
                    ? 'FULLY_RETURNED'
                    : 'PARTIALLY_RETURNED');

            $lockedSale->update([
                'total_returned_amount' => max(0, $newTotalReturned),
                'amount_paid' => $newAmountPaid,
                'balance_due' => $newBalanceDue,
                'payment_status' => $newPaymentStatus,
                'status' => $newSaleStatus,
            ]);

            // --- 4. Mark return as cancelled ---
            $salesReturn->update(['status' => 'CANCELLED']);

            // --- 5. Void the accounting journal ---
            app(AccountingPoster::class)->voidSource('sales_return', $salesReturn->id, $salesReturn->company_id, "Sales return {$salesReturn->return_number} cancelled");

            // --- 6. Audit log ---
            AuditLog::create([
                'company_id' => $salesReturn->company_id,
                'branch_id' => $salesReturn->branch_id,
                'user_id' => Auth::id(),
                'module' => 'sales_return',
                'action' => 'cancelled',
                'subject_type' => 'SalesReturn',
                'subject_id' => $salesReturn->id,
                'subject_name' => $salesReturn->return_number,
                'description' => "Sales return {$salesReturn->return_number} cancelled. Stock and refund reversed.",
            ]);
        });

        return $salesReturn->fresh(['items.product', 'items.batch', 'originalSale', 'customer', 'refund', 'creator']);
    }

    private function calculateDiscountAmount(float $grossBase, string $discountType, float $discountValue): float
    {
        if ($discountType === 'NONE') {
            return 0;
        }

        if ($discountType === 'PERCENTAGE') {
            return min($grossBase, $grossBase * ($discountValue / 100));
        }

        if ($discountType === 'FIXED') {
            return min($grossBase, $discountValue);
        }

        return 0;
    }
}
