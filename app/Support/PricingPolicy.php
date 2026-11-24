<?php

namespace App\Support;

use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Server-side price authority for sale-facing documents (sales,
 * quotations, proformas). The terminal submits a price it computed;
 * this class is the chokepoint that decides whether a deviation is
 * legitimate — never trust items.*.unit_price or the discount fields.
 *
 *  - unit_price below the product's catalog price for the requested
 *    price_type (selling_price / wholesale_price) requires
 *    sales.price_override. Below the product's cost_price the same
 *    permission applies — selling under cost is always a manager call.
 *  - Line and invoice discounts above the company's
 *    pos_max_discount_percent ceiling require sales.discount_override.
 *    A NULL/>=100 ceiling means the company has not set a cap.
 *  - On update, a re-submitted line identical to a stored item
 *    (same product, unit_price, discount_type, discount_value) is
 *    exempt — editing a quantity must not re-gate a price a manager
 *    already set. Matching is content-based because quotation and
 *    proforma updates delete and re-create their items.
 *
 * Price increases need no permission; the floor only bites downward.
 */
final class PricingPolicy
{
    private const EPS = 0.0001;

    /**
     * @param  array<int, array>  $items      validated items payload
     * @param  string             $priceType  'retail'|'wholesale'
     * @param  \Illuminate\Support\Collection|null $existingItems
     *        stored items for the unchanged-line exemption
     * @param  array{invoice_discount_type?: string, invoice_discount_value?: float|int|string} $document
     */
    public static function assert(
        array $items,
        string $priceType,
        ?\Illuminate\Support\Collection $existingItems,
        ?User $actor,
        array $document = []
    ): void {
        $canPriceOverride = (bool) ($actor?->hasPermission('sales.price_override'));
        $canDiscountOverride = (bool) ($actor?->hasPermission('sales.discount_override'));

        $cap = self::discountCapPercent();
        $violations = [];

        $products = Product::whereIn(
            'id',
            collect($items)->pluck('product_id')->filter()->unique()->all()
        )->get()->keyBy('id');

        $unchangedKeys = $existingItems
            ? $existingItems->mapWithKeys(fn ($i) => [self::lineKey($i->product_id, $i->unit_price, $i->discount_type, $i->discount_value) => true])
            : collect();

        foreach ($items as $i => $item) {
            if ($unchangedKeys->has(self::lineKey($item['product_id'] ?? null, $item['unit_price'] ?? 0, $item['discount_type'] ?? 'NONE', $item['discount_value'] ?? 0))) {
                continue;
            }

            $product = $products->get((int) ($item['product_id'] ?? 0));
            $name = $product?->name ?? ('Item '.($i + 1));
            $price = (float) ($item['unit_price'] ?? 0);
            $qty = (float) ($item['quantity'] ?? 0);

            if (! $canPriceOverride && $product) {
                $catalog = $priceType === 'wholesale'
                    ? (float) $product->wholesale_price
                    : (float) $product->selling_price;

                if ($catalog > 0 && $price < $catalog - self::EPS) {
                    $violations[] = "{$name}: price {$price} is below the catalog price {$catalog}.";
                }

                $cost = (float) ($product->cost_price ?? 0);
                if ($cost > 0 && $price < $cost - self::EPS) {
                    $violations[] = "{$name}: price {$price} is below cost {$cost}.";
                }
            }

            if (! $canDiscountOverride && $cap !== null) {
                self::assertDiscountWithinCap(
                    $name,
                    (string) ($item['discount_type'] ?? 'NONE'),
                    (float) ($item['discount_value'] ?? 0),
                    $qty * $price,
                    $cap,
                    $violations
                );
            }
        }

        if (! $canDiscountOverride && $cap !== null) {
            $afterLines = collect($items)->sum(fn ($item) => max(0.0,
                ($qty = (float) ($item['quantity'] ?? 0)) * ($price = (float) ($item['unit_price'] ?? 0))
                - self::lineDiscount($item, $qty * $price)
            ));
            self::assertDiscountWithinCap(
                'Invoice',
                (string) ($document['invoice_discount_type'] ?? 'NONE'),
                (float) ($document['invoice_discount_value'] ?? 0),
                $afterLines,
                $cap,
                $violations
            );
        }

        if ($violations) {
            throw new HttpResponseException(response()->json([
                'message' => __('The pricing on this document exceeds your permission.'),
                'pricing_override_required' => true,
                'violations' => $violations,
            ], 403));
        }
    }

    /**
     * The company's discount ceiling as a percentage. NULL when unset
     * or >= 100 (uncapped); below-catalog/below-cost floors are not
     * affected by this setting.
     */
    private static function discountCapPercent(): ?float
    {
        $companyId = BranchScope::companyId();
        if (! $companyId) {
            return null;
        }

        $cap = Company::whereKey($companyId)->value('pos_max_discount_percent');

        return $cap === null || (float) $cap >= 100.0 ? null : (float) $cap;
    }

    private static function assertDiscountWithinCap(
        string $label,
        string $type,
        float $value,
        float $base,
        float $cap,
        array &$violations
    ): void {
        $percent = match ($type) {
            'PERCENTAGE' => $value,
            'FIXED' => $base > self::EPS ? ($value / $base) * 100.0 : ($value > self::EPS ? 100.0 : 0.0),
            default => 0.0,
        };

        if ($percent > $cap + self::EPS) {
            $violations[] = sprintf(
                '%s: discount %.2f%% exceeds the %g%% limit.',
                $label,
                $percent,
                $cap
            );
        }
    }

    /** Content identity for the unchanged-line exemption. */
    private static function lineKey($productId, $price, $discountType, $discountValue): string
    {
        return implode('|', [
            (int) $productId,
            number_format((float) $price, 4, '.', ''),
            (string) $discountType,
            number_format((float) $discountValue, 4, '.', ''),
        ]);
    }

    private static function lineDiscount(array $item, float $grossBase): float
    {
        return match ((string) ($item['discount_type'] ?? 'NONE')) {
            'PERCENTAGE' => min($grossBase, $grossBase * ((float) ($item['discount_value'] ?? 0) / 100)),
            'FIXED' => min($grossBase, (float) ($item['discount_value'] ?? 0)),
            default => 0.0,
        };
    }
}
