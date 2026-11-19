<?php

namespace Modules\LoyaltyPromotions\Tests\Feature;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\LoyaltyPromotions\Database\Seeders\LoyaltyPromotionsSeeder;
use Modules\LoyaltyPromotions\Models\LpLoyaltyAccount;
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
}
