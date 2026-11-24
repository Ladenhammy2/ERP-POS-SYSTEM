<?php

namespace Modules\LoyaltyPromotions\Tests\Feature;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\Sale;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\LoyaltyPromotions\Database\Seeders\LoyaltyPromotionsSeeder;
use Modules\LoyaltyPromotions\Models\LpLoyaltyAccount;
use Modules\LoyaltyPromotions\Models\LpLoyaltyLedger;
use Modules\LoyaltyPromotions\Models\LpPromotion;
use Tests\TestCase;

class LoyaltyServiceAndControllersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'Loyalty Test Co', 'is_active' => true]);
        session(['current_company_id' => $this->company->id]);

        $this->admin = User::create([
            'name' => 'Loyalty Admin',
            'email' => 'loyalty_admin_'.uniqid().'@test.com',
            'password' => bcrypt('secret'),
            'role' => 'admin',
        ]);
        $this->admin->companies()->attach($this->company);

        (new LoyaltyPromotionsSeeder())->run();

        $this->actingAs($this->admin);
    }

    public function test_promotions_crud_and_simulation(): void
    {
        // 1. Create Promotion
        $res = $this->postJson('loyalty/api/promotions', [
            'name' => 'Summer BOGO',
            'type' => 'BOGO',
            'status' => 'ACTIVE',
            'priority' => 15,
            'conditions_json' => ['buy_quantity' => 2],
            'effects_json' => ['get_quantity' => 1, 'discount_percent' => 100],
        ])->assertStatus(201);

        $promoId = $res->json('data.id');
        $this->assertDatabaseHas('lp_promotions', ['id' => $promoId, 'name' => 'Summer BOGO']);

        // 2. List promotions
        $this->getJson('loyalty/api/promotions')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Summer BOGO']);

        // 3. Update Promotion
        $this->putJson("loyalty/api/promotions/{$promoId}", [
            'name' => 'Summer BOGO v2',
            'priority' => 20,
        ])->assertOk();

        $this->assertDatabaseHas('lp_promotions', ['id' => $promoId, 'name' => 'Summer BOGO v2', 'version' => 2]);

        // 4. Simulate promotion
        $this->postJson('loyalty/api/promotions/simulate', [
            'type' => 'PERCENTAGE_DISCOUNT',
            'effects_json' => ['percent' => 10],
            'days' => 30,
        ])->assertOk()->assertJsonStructure(['data' => [
            'sampled_sales_count',
            'qualifying_sales_count',
            'total_potential_discount',
        ]]);

        // 5. Delete promotion
        $this->deleteJson("loyalty/api/promotions/{$promoId}")->assertOk();
        $this->assertSoftDeleted('lp_promotions', ['id' => $promoId]);
    }

    public function test_promo_codes_generation_validation_and_export(): void
    {
        $promo = LpPromotion::create([
            'company_id' => $this->company->id,
            'name' => 'Voucher 10',
            'type' => 'FIXED_DISCOUNT',
            'status' => 'ACTIVE',
            'requires_code' => true,
        ]);

        // 1. Generate bulk codes
        $this->postJson('loyalty/api/promo-codes', [
            'promotion_id' => $promo->id,
            'is_bulk' => true,
            'count' => 5,
            'prefix' => 'SUMMER',
            'single_use' => true,
        ])->assertStatus(201)->assertJson(['count' => 5]);

        $this->assertSame(5, $promo->codes()->count());

        // 2. Create single code
        $this->postJson('loyalty/api/promo-codes', [
            'promotion_id' => $promo->id,
            'code' => 'SAVE50',
            'single_use' => false,
            'max_redemptions' => 100,
        ])->assertStatus(201);

        // 3. Online validation of code
        $this->postJson('loyalty/api/pos/validate-code', ['code' => 'SAVE50'])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.code', 'SAVE50');

        // Invalid code
        $this->postJson('loyalty/api/pos/validate-code', ['code' => 'NONEXISTENT'])
            ->assertStatus(422);

        // 4. Export CSV
        $this->get('loyalty/api/promo-codes/export?promotion_id='.$promo->id)
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }

    public function test_loyalty_program_settings_tiers_and_manual_adjust(): void
    {
        // 1. Get settings
        $this->getJson('loyalty/api/program')
            ->assertOk()
            ->assertJsonStructure(['program', 'tiers']);

        // 2. Update settings
        $this->putJson('loyalty/api/program', [
            'is_active' => true,
            'program_name' => 'VIP Club',
            'earn_rate' => 2.0,
            'point_value' => 0.02,
            'min_points_to_redeem' => 50,
            'max_discount_percentage' => 80.0,
            'expiry_months' => 24,
            'rounding_rule' => 'FLOOR',
        ])->assertOk();

        $this->assertDatabaseHas('lp_loyalty_programs', [
            'company_id' => $this->company->id,
            'program_name' => 'VIP Club',
            'min_points_to_redeem' => 50,
        ]);

        // 3. Create a Customer and adjust points
        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name' => 'Alice Shopper',
            'phone' => '123456789',
            'is_active' => true,
        ]);

        $this->postJson("loyalty/api/accounts/{$customer->id}/adjust", [
            'delta' => 250,
            'reason' => 'Welcome bonus for loyal shopper',
        ])->assertOk();

        $account = LpLoyaltyAccount::where('customer_id', $customer->id)->first();
        $this->assertNotNull($account);
        $this->assertSame(250, (int) $account->current_balance);

        // 4. POS customer lookup
        $lookup = $this->getJson("loyalty/api/pos/lookup-customer?customer_id={$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.account.current_balance', 250);
        $this->assertEquals(5.0, (float) $lookup->json('data.account.cash_value')); // 250 * 0.02

        // 5. Reports overview
        $this->getJson('loyalty/api/reports/overview')
            ->assertOk()
            ->assertJsonPath('data.total_outstanding_points', 250);
    }

    public function test_draft_completed_later_posts_the_stamped_loyalty_earn(): void
    {
        // A draft sale stamped with loyalty_points_earned at store time must
        // post that earn when complete() flips it to COMPLETED — previously
        // the points displayed on the sale but never reached the ledger.
        $customer = Customer::create(['name' => 'Loyalty Draft Cust', 'is_active' => true]);
        $product = Product::create([
            'name' => 'Loyalty Widget', 'sku' => 'LOY-1', 'type' => 'physical',
            'cost_price' => 5, 'selling_price' => 10, 'is_active' => true, 'track_stock' => true,
        ]);
        ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'B-LOY-1',
            'initial_quantity' => 50, 'current_quantity' => 50, 'unit_cost' => 5,
        ]);
        MasterProductStock::getOrCreateForProduct($product->id, null)
            ->update(['quantity' => 50, 'available_quantity' => 50, 'reserved_quantity' => 0]);

        $this->postJson('api/sales', [
            'customer_id' => $customer->id,
            'status' => 'DRAFT',
            'sale_date' => now()->toDateString(),
            'items' => [[
                'product_id' => $product->id, 'quantity' => 10, 'unit_price' => 10,
                'discount_type' => 'NONE', 'discount_value' => 0,
            ]],
        ])->assertSuccessful();

        $sale = Sale::latest('id')->firstOrFail();
        $this->assertSame('DRAFT', $sale->status);
        $earned = (int) $sale->loyalty_points_earned;
        $this->assertGreaterThan(0, $earned, 'draft should carry the priced earn');
        $this->assertSame(0, LpLoyaltyLedger::count(), 'nothing posts while still a draft');

        $this->postJson("api/sales/{$sale->id}/complete")->assertOk();
        $sale = $sale->fresh();
        $this->assertSame('COMPLETED', $sale->status);

        $this->assertDatabaseHas('lp_loyalty_ledger', [
            'reason' => 'EARN',
            'order_id' => $sale->id,
            'delta' => $earned,
        ]);
        $account = LpLoyaltyAccount::where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame($earned, (int) $account->current_balance);
        $this->assertSame($earned, (int) $account->lifetime_points);
    }

    public function test_update_draft_to_completed_posts_the_stamped_loyalty_earn(): void
    {
        $customer = Customer::create(['name' => 'Loyalty Update Cust', 'is_active' => true]);
        $product = Product::create([
            'name' => 'Loyalty Gadget', 'sku' => 'LOY-2', 'type' => 'physical',
            'cost_price' => 5, 'selling_price' => 20, 'is_active' => true, 'track_stock' => true,
        ]);
        ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'B-LOY-2',
            'initial_quantity' => 50, 'current_quantity' => 50, 'unit_cost' => 5,
        ]);
        MasterProductStock::getOrCreateForProduct($product->id, null)
            ->update(['quantity' => 50, 'available_quantity' => 50, 'reserved_quantity' => 0]);

        $this->postJson('api/sales', [
            'customer_id' => $customer->id,
            'status' => 'DRAFT',
            'sale_date' => now()->toDateString(),
            'items' => [[
                'product_id' => $product->id, 'quantity' => 5, 'unit_price' => 20,
                'discount_type' => 'NONE', 'discount_value' => 0,
            ]],
        ])->assertSuccessful();
        $sale = Sale::latest('id')->firstOrFail();
        $earned = (int) $sale->loyalty_points_earned;
        $this->assertGreaterThan(0, $earned);

        $this->putJson("api/sales/{$sale->id}", [
            'customer_id' => $customer->id,
            'status' => 'COMPLETED',
            'sale_date' => now()->toDateString(),
            'items' => [[
                'product_id' => $product->id, 'quantity' => 5, 'unit_price' => 20,
                'discount_type' => 'NONE', 'discount_value' => 0,
            ]],
        ])->assertOk();

        $sale = $sale->fresh();
        $this->assertSame('COMPLETED', $sale->status);
        $this->assertDatabaseHas('lp_loyalty_ledger', [
            'reason' => 'EARN',
            'order_id' => $sale->id,
            'delta' => $earned,
        ]);
    }

    private function stockedProduct(string $sku, float $price = 10): Product
    {
        $product = Product::create([
            'name' => 'Loyalty ' . $sku, 'sku' => $sku, 'type' => 'physical',
            'cost_price' => 5, 'selling_price' => $price, 'is_active' => true, 'track_stock' => true,
        ]);
        ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'B-' . $sku,
            'initial_quantity' => 100, 'current_quantity' => 100, 'unit_cost' => 5,
        ]);
        MasterProductStock::getOrCreateForProduct($product->id, null)
            ->update(['quantity' => 100, 'available_quantity' => 100, 'reserved_quantity' => 0]);
        return $product;
    }

    private function draftSale(Customer $customer, Product $product, float $qty): Sale
    {
        $this->postJson('api/sales', [
            'customer_id' => $customer->id,
            'status' => 'DRAFT',
            'sale_date' => now()->toDateString(),
            'items' => [[
                'product_id' => $product->id, 'quantity' => $qty, 'unit_price' => (float) $product->selling_price,
                'discount_type' => 'NONE', 'discount_value' => 0,
            ]],
        ])->assertSuccessful();
        return Sale::latest('id')->firstOrFail();
    }

    public function test_makedraft_reverses_loyalty_and_recomplete_reposts(): void
    {
        $customer = Customer::create(['name' => 'Revert Cust', 'is_active' => true]);
        $product = $this->stockedProduct('REV-1');
        $sale = $this->draftSale($customer, $product, 10);
        $earned = (int) $sale->loyalty_points_earned;
        $this->assertGreaterThan(0, $earned);

        $this->postJson("api/sales/{$sale->id}/complete")->assertOk();
        $account = LpLoyaltyAccount::where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame($earned, (int) $account->current_balance);

        // Revert to draft — the earn leaves the ledger with the sale.
        $this->postJson("api/sales/{$sale->id}/make-draft")->assertOk();
        $this->assertSame('DRAFT', $sale->fresh()->status);
        $account->refresh();
        $this->assertSame(0, (int) $account->current_balance);
        $this->assertDatabaseHas('lp_loyalty_ledger', [
            'reason' => 'VOID_EARN', 'order_id' => $sale->id, 'delta' => -$earned,
        ]);

        // Completing it again reposts the same points — no double, none lost.
        $this->postJson("api/sales/{$sale->id}/complete")->assertOk();
        $this->assertSame('COMPLETED', $sale->fresh()->status);
        $account->refresh();
        $this->assertSame($earned, (int) $account->current_balance);
        $net = (int) LpLoyaltyLedger::where('order_id', $sale->id)->where('reason', '!=', 'VOID_REDEEM')->sum('delta');
        $this->assertSame($earned, $net);
    }

    public function test_convert_to_proforma_reverses_loyalty(): void
    {
        $customer = Customer::create(['name' => 'Conv Cust', 'is_active' => true]);
        $product = $this->stockedProduct('CONV-1');
        $sale = $this->draftSale($customer, $product, 10);
        $earned = (int) $sale->loyalty_points_earned;

        $this->postJson("api/sales/{$sale->id}/complete")->assertOk();
        $account = LpLoyaltyAccount::where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame($earned, (int) $account->current_balance);

        $this->postJson("api/sales/{$sale->id}/make-proforma")->assertSuccessful();
        $this->assertSame('CONVERTED', $sale->fresh()->status);
        $this->assertSame(0, (int) $account->fresh()->current_balance);
        $this->assertDatabaseHas('lp_loyalty_ledger', [
            'reason' => 'VOID_EARN', 'order_id' => $sale->id, 'delta' => -$earned,
        ]);
        $this->assertDatabaseHas('proformas', ['customer_id' => $customer->id, 'status' => 'DRAFT']);
    }

    public function test_overview_earned_drops_when_sale_is_reverted(): void
    {
        $customer = Customer::create(['name' => 'KPI Cust', 'is_active' => true]);
        $product = $this->stockedProduct('KPI-1');
        $sale = $this->draftSale($customer, $product, 10);
        $earned = (int) $sale->loyalty_points_earned;
        $this->assertGreaterThan(0, $earned);

        $this->postJson("api/sales/{$sale->id}/complete")->assertOk();

        $before = $this->getJson('loyalty/api/reports/overview')->assertOk()
            ->json('data.total_points_earned');
        $this->assertSame($earned, (int) $before);

        $this->postJson("api/sales/{$sale->id}/make-draft")->assertOk();

        $after = $this->getJson('loyalty/api/reports/overview')->assertOk()
            ->json('data.total_points_earned');
        $this->assertSame(0, (int) $after);
    }

    public function test_permanent_delete_reverses_loyalty(): void
    {
        $customer = Customer::create(['name' => 'Delete Cust', 'is_active' => true]);
        $product = $this->stockedProduct('DEL-1');
        $sale = $this->draftSale($customer, $product, 10);
        $earned = (int) $sale->loyalty_points_earned;

        $this->postJson("api/sales/{$sale->id}/complete")->assertOk();
        $account = LpLoyaltyAccount::where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame($earned, (int) $account->current_balance);

        // Soft-delete keeps the points — the bin is restorable.
        $this->deleteJson("api/sales/{$sale->id}")->assertOk();
        $this->assertSame($earned, (int) $account->fresh()->current_balance);

        // Permanent deletion claws them back.
        $this->deleteJson("api/trash/sales/{$sale->id}")->assertOk();
        $this->assertSame(0, (int) $account->fresh()->current_balance);
        $this->assertDatabaseHas('lp_loyalty_ledger', [
            'reason' => 'VOID_EARN', 'order_id' => $sale->id, 'delta' => -$earned,
        ]);
    }
}
