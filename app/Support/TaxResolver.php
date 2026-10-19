<?php

namespace App\Support;

use App\Models\POSbot\Product;
use App\Models\POSbot\TaxRate;

/**
 * Single source of truth for transaction tax.
 *
 * Tax is a statutory value — it is derived from the product's configured rate
 * (or an explicitly chosen rate id), never trusted from request input. This is
 * what closes the client-trusted tax_rate hole: controllers may accept a
 * tax_rate_id, but the percentage applied always comes from the tax_rates row.
 *
 * Inclusive vs exclusive: exclusive prices carry tax on top
 * (line_total = net_base + tax); inclusive prices already contain tax
 * (line_total = net_base, tax extracted inside it). Either way the stored
 * invariant holds: line_total = net_base + tax_amount.
 */
final class TaxResolver
{
    /**
     * Resolve a submitted tax_rate_id against the tenant scope. Returns null
     * when absent or not found — callers then fall back to the product default.
     */
    public static function find(?int $taxRateId): ?TaxRate
    {
        if (! $taxRateId) {
            return null;
        }

        // BelongsToCompany scope already confines this to the session company.
        return TaxRate::where('is_active', true)->find($taxRateId);
    }

    /**
     * The rate that should apply to a sale/purchase line. An explicitly chosen
     * rate wins; otherwise the product's configured rate; otherwise untaxed.
     *
     * @return array{rate: float, tax_rate_id: int|null, tax_type: string}
     */
    public static function forItem(?Product $product, ?TaxRate $override = null): array
    {
        $rate = $override ?? (
            $product?->relationLoaded('taxRate')
                ? $product->taxRate
                : static::find($product?->tax_rate_id ? (int) $product->tax_rate_id : null)
        );

        if ($rate && ! $rate->is_active) {
            $rate = null;
        }

        return [
            'rate' => $rate ? $rate->effectiveRate() : 0.0,
            'tax_rate_id' => $rate?->id,
            'tax_type' => ($product?->tax_type === 'inclusive') ? 'inclusive' : 'exclusive',
        ];
    }

    /**
     * Split a taxable amount into (pre-tax base, tax, total).
     * $taxableBase is the post-discount amount the tax applies to.
     *
     * @return array{net_base: float, tax_amount: float, line_total: float}
     */
    public static function computeLine(float $taxableBase, float $rate, string $taxType = 'exclusive'): array
    {
        if ($taxType === 'inclusive' && $rate > 0) {
            $netBase = $taxableBase / (1 + $rate / 100);
            $tax = $taxableBase - $netBase;

            return [
                'net_base' => $netBase,
                'tax_amount' => $tax,
                'line_total' => $taxableBase,
            ];
        }

        $tax = $taxableBase * ($rate / 100);

        return [
            'net_base' => $taxableBase,
            'tax_amount' => $tax,
            'line_total' => $taxableBase + $tax,
        ];
    }

    /**
     * Order-level taxes (service charge, freight tax) are always exclusive —
     * applied on top of the discounted line total.
     */
    public static function computeOrderTax(float $base, ?TaxRate $rate): array
    {
        if (! $rate) {
            return ['order_tax_rate' => 0.0, 'order_tax_amount' => 0.0, 'order_tax_rate_id' => null];
        }

        return [
            'order_tax_rate' => $rate->effectiveRate(),
            'order_tax_amount' => $base * ($rate->effectiveRate() / 100),
            'order_tax_rate_id' => $rate->id,
        ];
    }
}
