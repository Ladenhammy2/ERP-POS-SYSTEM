<?php

namespace Modules\LoyaltyPromotions\Tests\Feature;

use Modules\LoyaltyPromotions\Services\PricingEngine;
use Tests\TestCase;

class PricingEngineTest extends TestCase
{
    private PricingEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new PricingEngine();
    }

    public function test_golden_cases_from_json_fixtures(): void
    {
        $fixturePath = __DIR__.'/../fixtures/pricing_golden_cases.json';
        $this->assertFileExists($fixturePath);

        $json = json_decode(file_get_contents($fixturePath), true);
        $this->assertIsArray($json);
        $this->assertNotEmpty($json['cases'] ?? []);

        foreach ($json['cases'] as $case) {
            $input = $case['input'];
            $expected = $case['expected'];

            $res = $this->engine->price(
                cart: $input['cart'],
                customer: $input['customer'] ?? null,
                now: $input['now'] ?? '2026-11-18 12:00:00',
                activePromotions: $input['activePromotions'] ?? [],
                enteredCodes: $input['enteredCodes'] ?? [],
                pointsToRedeem: (int) ($input['pointsToRedeem'] ?? 0),
                loyaltyProgram: $input['loyaltyProgram'] ?? [],
                precision: (int) ($input['precision'] ?? 2),
                branchId: $input['branchId'] ?? null,
                channel: $input['channel'] ?? 'pos'
            );

            // Assert totals match expected
            if (isset($expected['totals'])) {
                foreach ($expected['totals'] as $key => $val) {
                    $this->assertEquals(
                        $val,
                        $res['totals'][$key],
                        "Case '{$case['name']}' totals.{$key} expected {$val}, got {$res['totals'][$key]}"
                    );
                }
            }

            // Assert loyalty match expected
            if (isset($expected['loyalty'])) {
                foreach ($expected['loyalty'] as $key => $val) {
                    $this->assertEquals(
                        $val,
                        $res['loyalty'][$key],
                        "Case '{$case['name']}' loyalty.{$key} expected {$val}, got {$res['loyalty'][$key]}"
                    );
                }
            }
        }
    }

    public function test_exclusive_promotion_blocks_stacking(): void
    {
        $cart = [
            ['id' => 1, 'product_id' => 10, 'quantity' => 1, 'unit_price' => 100.0, 'tax_rate' => 0]
        ];

        $promos = [
            [
                'id' => 1,
                'name' => 'VIP Exclusive 30% Off',
                'type' => 'PERCENTAGE_DISCOUNT',
                'priority' => 50,
                'exclusive' => true,
                'conditions_json' => [],
                'effects_json' => ['percent' => 30]
            ],
            [
                'id' => 2,
                'name' => 'Regular 10% Off',
                'type' => 'PERCENTAGE_DISCOUNT',
                'priority' => 10,
                'exclusive' => false,
                'conditions_json' => [],
                'effects_json' => ['percent' => 10]
            ]
        ];

        $res = $this->engine->price(cart: $cart, activePromotions: $promos);

        $this->assertEquals(30.0, $res['totals']['promo_discount_total']);
        $this->assertCount(1, $res['applied_promotions']);
        $this->assertSame(1, $res['applied_promotions'][0]['promotion_id']);
    }

    public function test_stack_group_conflict_resolution_picks_highest_savings(): void
    {
        $cart = [
            ['id' => 1, 'product_id' => 10, 'quantity' => 1, 'unit_price' => 100.0, 'tax_rate' => 0]
        ];

        $promos = [
            [
                'id' => 1,
                'name' => '15% Off Group',
                'type' => 'PERCENTAGE_DISCOUNT',
                'priority' => 20,
                'stack_group' => 'item_promo',
                'conditions_json' => [],
                'effects_json' => ['percent' => 15] // $15 off
            ],
            [
                'id' => 2,
                'name' => '$20 Off Group',
                'type' => 'FIXED_DISCOUNT',
                'priority' => 10,
                'stack_group' => 'item_promo',
                'conditions_json' => [],
                'effects_json' => ['amount' => 20] // $20 off (better savings!)
            ]
        ];

        $res = $this->engine->price(cart: $cart, activePromotions: $promos);

        $this->assertEquals(15.0, $res['totals']['promo_discount_total']);
    }

    public function test_largest_remainder_proportional_penny_distribution(): void
    {
        // 3 items of $10.00 each = $30.00.
        // Order discount of $10.00: 10/3 = 3.333333...
        // The shares must sum to EXACTLY $10.00 (e.g. 3.34, 3.33, 3.33)
        $cart = [
            ['id' => 1, 'product_id' => 1, 'quantity' => 1, 'unit_price' => 10.0, 'tax_rate' => 0],
            ['id' => 2, 'product_id' => 2, 'quantity' => 1, 'unit_price' => 10.0, 'tax_rate' => 0],
            ['id' => 3, 'product_id' => 3, 'quantity' => 1, 'unit_price' => 10.0, 'tax_rate' => 0],
        ];

        $promos = [
            [
                'id' => 1,
                'name' => '$10 Off Order',
                'type' => 'FIXED_DISCOUNT',
                'priority' => 10,
                'conditions_json' => ['min_spend' => 20],
                'effects_json' => ['amount' => 10.0]
            ]
        ];

        $res = $this->engine->price(cart: $cart, activePromotions: $promos);

        $allocatedSum = array_sum(array_column($res['lines'], 'allocated_order_discount'));
        $this->assertEquals(10.0, round($allocatedSum, 2));

        $netSum = array_sum(array_column($res['lines'], 'line_total'));
        $this->assertEquals(20.0, round($netSum, 2));
    }

    public function test_loyalty_earning_and_redemption_caps(): void
    {
        $cart = [
            ['id' => 1, 'product_id' => 1, 'quantity' => 2, 'unit_price' => 100.0, 'tax_rate' => 0]
        ];

        $customer = [
            'id' => 99,
            'tier_id' => 2,
            'tier_multiplier' => 1.25, // Gold 1.25x
            'current_balance' => 1000,
        ];

        $program = [
            'is_active' => true,
            'earn_rate' => 1.0,
            'point_value' => 0.01,
            'min_points_to_redeem' => 100,
            'max_points_per_order' => 500, // Capped at 500 pts max ($5.00)
            'max_discount_percentage' => 50.0,
            'rounding_rule' => 'ROUND',
        ];

        // Cashier requests 800 pts, but cap is 500
        $res = $this->engine->price(
            cart: $cart,
            customer: $customer,
            pointsToRedeem: 800,
            loyaltyProgram: $program
        );

        $this->assertSame(500, $res['loyalty']['points_redeemed']);
        $this->assertEquals(5.0, $res['loyalty']['redemption_discount']);
        $this->assertEquals(195.0, $res['totals']['grand_total']);

        // Earn: net $195 * 1.0 earn_rate * 1.25 tier_multiplier = 243.75 -> round to 244
        $this->assertSame(244, $res['loyalty']['points_to_earn']);
    }
}
