<?php

namespace App\Support;

/**
 * SQL fragments for allocating a document's header-level invoice discount
 * across its line items.
 *
 * The item tables store only line-level discounts (`discount_amount`) and a
 * line-level net (`net_base`); the invoice discount lives on the document
 * header (`invoice_discount_amount`). Report aggregates that sum item
 * columns therefore silently dropped the invoice discount — revenue and
 * profit were overstated and the discount column read zero for a sale that
 * only had an invoice discount.
 *
 * Allocation is proportional to each item's net_base — the same rule
 * SalesReturnService uses when it splits `invoice_discount_share` across
 * `sales_return_items` — so SUM(share) over a document's items equals
 * `invoice_discount_amount` exactly whenever `net_subtotal` > 0.
 *
 * A document with net_subtotal = 0 cannot carry an invoice discount (the
 * store path caps it at the subtotal); NULLIF guards the division anyway.
 */
final class InvoiceDiscount
{
    /**
     * Per-row allocated share of a sale's invoice discount. Requires the
     * sales table to be joined under `$salesAlias` (default `sales`).
     *
     * Usage: DB::raw('SUM(net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue')
     */
    public static function saleItemShareSql(string $itemsAlias = 'sale_items', string $salesAlias = 'sales'): string
    {
        return "{$itemsAlias}.net_base * COALESCE({$salesAlias}.invoice_discount_amount, 0)"
            . " / NULLIF({$salesAlias}.net_subtotal, 0)";
    }

    /**
     * Per-row allocated share of a purchase order's invoice discount.
     * Requires the purchase_orders table joined under `$ordersAlias`.
     */
    public static function purchaseItemShareSql(string $itemsAlias = 'purchase_order_items', string $ordersAlias = 'purchase_orders'): string
    {
        return "{$itemsAlias}.net_cost * COALESCE({$ordersAlias}.invoice_discount_amount, 0)"
            . " / NULLIF({$ordersAlias}.net_subtotal, 0)";
    }
}
