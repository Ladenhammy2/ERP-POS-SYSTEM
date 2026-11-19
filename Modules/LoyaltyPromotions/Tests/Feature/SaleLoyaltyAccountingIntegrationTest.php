<?php

namespace Modules\LoyaltyPromotions\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\POSbot\TaxRate;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\LoyaltyPromotions\Database\Seeders\LoyaltyPromotionsSeeder;
use Modules\LoyaltyPromotions\Models\LpLoyaltyAccount;
use Modules\LoyaltyPromotions\Models\LpLoyaltyLedger;
use Modules\LoyaltyPromotions\Models\LpPromotion;
use Tests\TestCase;

class SaleLoyaltyAccountingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Company $company;
    private Branch $branch;
    private Customer $customer;
    private Product $shirt;
    private Product $jeans;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'Loyalty Retail Co', 'is_active' => true]);
        session(['current_company_id' => $this->company->id]);

        $this->branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Main Till', 'is_active' => true]);
        session(['current_branch_id' => $this->branch->id]);

        $this->admin = User::create([
            'name' => 'Cashier Lead',
            'email' => 'cashier_'.uniqid().'@retail.com',
            'password' => bcrypt('secret'),
            'role' => 'admin',
        ]);
        $this->admin->companies()->attach($this->company);
        $this->admin->branches()->attach($this->branch);

        (new LoyaltyPromotionsSeeder())->run();

        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'name' => 'Loyal Bob',
            'phone' => '0712345678',
            'is_active' => true,
        ]);

        $this->shirt = Product::create([
            'company_id' => $this->company->id,
            'name' => 'Cotton Shirt',
            'sku' => 'SHIRT-1',
            'selling_price' => 20.0,
            'cost_price' => 10.0,
            'track_stock' => false,
            'is_active' => true,
            'tax_type' => 'exclusive',
        ]);

        $this->jeans = Product::create([
            'company_id' => $this->company->id,
            'name' => 'Denim Jeans',
            'sku' => 'JEANS-1',
            'selling_price' => 50.0,
            'cost_price' => 25.0,
            'track_stock' => false,
            'is_active' => true,
            'tax_type' => 'exclusive',
        ]);

        $this->actingAs($this->admin);
    }

    public function test_sale_with_promotions_and_loyalty_earning(): void
    {
        // 1. Create BOGO promotion: Buy 2 shirts get 1 free
        LpPromotion::create([
            'company_id' => $this->company->id,
            'name' => 'Buy 2 Shirts Get 1 Free',
            'type' => 'BOGO',
            'status' => 'ACTIVE',
            'priority' => 10,
            'conditions_json' => ['product_ids' => [$this->shirt->id], 'buy_quantity' => 2],
            'effects_json' => ['get_quantity' => 1, 'discount_percent' => 100],
        ]);

        // Cart: 3 shirts at $20 = $60 gross. With BOGO: 1 shirt free ($20 off) -> $40 grand total.
        $payload = [
            'customer_id' => $this->customer->id,
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'branch_id' => $this->branch->id,
            'items' => [
                [
                    'product_id' => $this->shirt->id,
                    'quantity' => 3,
                    'unit_price' => 20.0,
                    'discount_type' => 'NONE',
                    'discount_value' => 0,
                ],
            ],
            'payment' => [
                'enabled' => true,
                'method' => 'CASH',
                'amount' => 40.0,
                'date' => now()->toDateString(),
            ],
        ];

        $res = $this->postJson('api/sales', $payload)->assertStatus(201);
        $saleId = $res->json('data.id');

        $sale = Sale::find($saleId);
        $this->assertNotNull($sale);
        $this->assertEquals(40.0, (float) $sale->grand_total);
        $this->assertEquals(20.0, (float) $sale->promotions_discount_amount);
        $this->assertGreaterThan(0, (int) $sale->loyalty_points_earned);

        // Verify points ledger row created
        $this->assertDatabaseHas('lp_loyalty_ledger', [
            'company_id' => $this->company->id,
            'order_id' => $sale->id,
            'reason' => 'EARN',
            'delta' => (int) $sale->loyalty_points_earned,
        ]);

        // Verify customer account has earned points
        $account = LpLoyaltyAccount::where('customer_id', $this->customer->id)->first();
        $this->assertNotNull($account);
        $this->assertEquals((int) $sale->loyalty_points_earned, (int) $account->current_balance);
    }

    public function test_sale_with_loyalty_points_redemption(): void
    {
        // Give customer 1,000 points ($10.00 cash value at 100 pts = $1.00)
        app('loyalty.service')->manualAdjust($this->customer->id, 1000, 'Opening loyalty points balance');

        // Buy 1 jeans for $50.00. Redeem 500 points ($5.00 off). Grand total should be $45.00.
        $payload = [
            'customer_id' => $this->customer->id,
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'branch_id' => $this->branch->id,
            'points_to_redeem' => 500,
            'items' => [
                [
                    'product_id' => $this->jeans->id,
                    'quantity' => 1,
                    'unit_price' => 50.0,
                    'discount_type' => 'NONE',
                    'discount_value' => 0,
                ],
            ],
            'payment' => [
                'enabled' => true,
                'method' => 'CASH',
                'amount' => 45.0,
                'date' => now()->toDateString(),
            ],
        ];

        $res = $this->postJson('api/sales', $payload)->assertStatus(201);
        $saleId = $res->json('data.id');

        $sale = Sale::find($saleId);
        $this->assertNotNull($sale);
        $this->assertEquals(45.0, (float) $sale->grand_total);
        $this->assertEquals(500, (int) $sale->loyalty_points_redeemed);
        $this->assertEquals(5.0, (float) $sale->loyalty_discount_amount);

        // Customer's points balance should have deducted 500 points (and added points earned on $45)
        $account = LpLoyaltyAccount::where('customer_id', $this->customer->id)->first();
        $this->assertNotNull($account);
        $this->assertDatabaseHas('lp_loyalty_ledger', [
            'company_id' => $this->company->id,
            'order_id' => $sale->id,
            'reason' => 'REDEEM',
            'delta' => -500,
        ]);
    }

    public function test_sales_return_proportionally_reverses_earned_and_restores_redeemed(): void
    {
        // 1. Give customer 1,000 points
        app('loyalty.service')->manualAdjust($this->customer->id, 1000, 'Opening balance');

        // 2. Buy 2 jeans at $50 = $100. Redeem 500 points ($5 off) -> $95 grand total.
        $payload = [
            'customer_id' => $this->customer->id,
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'branch_id' => $this->branch->id,
            'points_to_redeem' => 500,
            'items' => [
                [
                    'product_id' => $this->jeans->id,
                    'quantity' => 2,
                    'unit_price' => 50.0,
                    'discount_type' => 'NONE',
                    'discount_value' => 0,
                ],
            ],
            'payment' => [
                'enabled' => true,
                'method' => 'CASH',
                'amount' => 95.0,
                'date' => now()->toDateString(),
            ],
        ];

        $res = $this->postJson('api/sales', $payload)->assertStatus(201);
        $saleId = $res->json('data.id');
        $sale = Sale::with('items')->find($saleId);

        $earnedPoints = (int) $sale->loyalty_points_earned;
        $this->assertGreaterThan(0, $earnedPoints);

        // 3. Return 1 of the 2 jeans (50% return ratio)
        $saleItemId = $sale->items->first()->id;
        $returnPayload = [
            'sale_id' => $sale->id,
            'return_date' => now()->toDateString(),
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
            'items' => [
                [
                    'sale_item_id' => $saleItemId,
                    'quantity' => 1,
                    'condition' => 'RESALABLE',
                ],
            ],
        ];

        $this->postJson('api/sales-returns', $returnPayload)->assertStatus(201);

        // 4. Verify proportional clawback of earned points
        $this->assertDatabaseHas('lp_loyalty_ledger', [
            'company_id' => $this->company->id,
            'order_id' => $sale->id,
            'reason' => 'REFUND_EARN_REVERSAL',
        ]);

        // 5. Verify proportional restoral of redeemed points (~250 points restored)
        $this->assertDatabaseHas('lp_loyalty_ledger', [
            'company_id' => $this->company->id,
            'order_id' => $sale->id,
            'reason' => 'REFUND_REDEEM_RESTORAL',
            'delta' => 250,
        ]);
    }
}
