<?php

namespace Modules\LoyaltyPromotions\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\LoyaltyPromotions\Database\Seeders\LoyaltyPromotionsSeeder;
use Modules\LoyaltyPromotions\Models\LpOfflineAudit;
use Modules\LoyaltyPromotions\Models\LpLoyaltyProgram;
use Modules\LoyaltyPromotions\Models\LpPromoCode;
use Modules\LoyaltyPromotions\Models\LpPromotion;
use Tests\TestCase;

/**
 * Offline POS loyalty sync — the terminal sells with a point-in-time
 * snapshot of program/promo data; the server re-prices authoritatively at
 * sync and writes lp_offline_audits rows for what drifted.
 */
class OfflineLoyaltySyncTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Company $company;
    private Branch $branch;
    private Customer $customer;
    private Product $product;
    private PosRegister $register;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->company = Company::create(['name' => 'Loyalty Offline Co', 'is_active' => true]);
        $this->admin->companies()->attach($this->company);
        Session::put('current_company_id', $this->company->id);

        $this->branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Main', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch);
        Session::put('current_branch_id', $this->branch->id);

        (new LoyaltyPromotionsSeeder())->run();

        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'name' => 'Offline Bob',
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'company_id' => $this->company->id,
            'name' => 'Widget',
            'sku' => 'WGT-1',
            'selling_price' => 50.0,
            'cost_price' => 20.0,
            'track_stock' => false,
            'is_active' => true,
            'tax_type' => 'exclusive',
        ]);

        $this->register = PosRegister::create([
            'company_id' => $this->company->id,
            'register_no' => 'REG-' . uniqid(),
            'user_id' => $this->admin->id,
            'status' => 'OPEN',
            'opened_at' => now(),
            'branch_id' => $this->branch->id,
            'opening_float' => 100,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin);
    }

    private function program(array $overrides = []): LpLoyaltyProgram
    {
        return LpLoyaltyProgram::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $this->company->id],
            array_merge([
                'is_active' => true,
                'program_name' => 'Rewards',
                'earn_rate' => 1.0,
                'point_value' => 0.01,
                'min_points_to_redeem' => 100,
                'max_discount_percentage' => 100,
                'rounding_rule' => 'ROUND',
            ], $overrides)
        );
    }

    private function offlineSaleItem(array $payload, ?array $snapshot = null): array
    {
        return [
            'type' => 'sale',
            'client_request_id' => 'off-loy-' . uniqid(),
            'occurred_at' => now()->toIso8601String(),
            'occurred_local_date' => now()->toDateString(),
            'offline_ref' => 'OFF-test-' . substr(uniqid(), -4),
            'register_id' => $this->register->id,
            'payload' => $payload,
            'client_snapshot' => $snapshot,
        ];
    }

    private function salePayload(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'branch_id' => $this->branch->id,
            'items' => [[
                'product_id' => $this->product->id,
                'quantity' => 1,
                'unit_price' => 50.0,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
            'payment' => ['enabled' => true, 'method' => 'CASH', 'amount' => 50.0, 'date' => now()->toDateString()],
        ], $overrides);
    }

    public function test_offline_sale_redeems_points_within_cap(): void
    {
        $this->program(['offline_max_points' => 300]);
        app('loyalty.service')->manualAdjust($this->customer->id, 1000, 'Opening');

        $payload = $this->salePayload(['points_to_redeem' => 200]);
        $payload['payment']['amount'] = 48.0; // $50 - $2 loyalty discount

        $res = $this->postJson('/api/offline/sync', ['items' => [$this->offlineSaleItem($payload)]]);
        $res->assertOk();
        $this->assertSame('SYNCED', $res->json('data.results.0.status'));

        $sale = Sale::firstOrFail();
        $this->assertSame(200, (int) $sale->loyalty_points_redeemed);
        $this->assertSame(2.0, (float) $sale->loyalty_discount_amount);
        $this->assertDatabaseHas('lp_loyalty_ledger', ['reason' => 'REDEEM', 'delta' => -200]);
    }

    public function test_offline_redeem_capped_by_offline_max_points(): void
    {
        $this->program(['offline_max_points' => 300]);
        app('loyalty.service')->manualAdjust($this->customer->id, 2000, 'Opening');

        // Till let the customer redeem 500 — the program's offline cap is 300.
        $payload = $this->salePayload(['points_to_redeem' => 500]);
        $payload['payment']['amount'] = 47.0; // server will charge 47 ($3 discount)

        $res = $this->postJson('/api/offline/sync', ['items' => [
            $this->offlineSaleItem($payload, [
                'grand_total' => 45.0,          // what the till charged
                'points_redeemed' => 500,       // what the till thought it redeemed
                'applied_promotions' => [],
            ]),
        ]]);
        $res->assertOk();
        $this->assertSame('SYNCED', $res->json('data.results.0.status'));

        $sale = Sale::firstOrFail();
        $this->assertSame(300, (int) $sale->loyalty_points_redeemed);
        $this->assertSame(3.0, (float) $sale->loyalty_discount_amount);

        // Both discrepancies land in the audit trail — total drift AND the
        // clipped redemption.
        $this->assertDatabaseHas('lp_offline_audits', [
            'company_id' => $this->company->id,
            'sale_id' => $sale->id,
            'type' => 'POINTS_REDEMPTION_MISMATCH',
            'status' => 'FLAGGED',
        ]);
        $this->assertDatabaseHas('lp_offline_audits', [
            'company_id' => $this->company->id,
            'sale_id' => $sale->id,
            'type' => 'TOTAL_DISCREPANCY',
            'status' => 'FLAGGED',
        ]);
    }

    public function test_promo_version_mismatch_flagged_when_rules_changed(): void
    {
        $this->program();
        $promo = LpPromotion::create([
            'company_id' => $this->company->id,
            'name' => '10% Off Everything',
            'type' => 'PERCENTAGE_DISCOUNT',
            'status' => 'ACTIVE',
            'conditions_json' => ['min_spend' => 1],
            'effects_json' => ['percent' => 10],
            'version' => 3,
        ]);

        $payload = $this->salePayload(['promo_codes' => []]);

        $res = $this->postJson('/api/offline/sync', ['items' => [
            $this->offlineSaleItem($payload, [
                'grand_total' => 45.0, // 10% off — matches server
                'applied_promotions' => [
                    ['promotion_id' => $promo->id, 'name' => $promo->name, 'version' => 1], // stale
                ],
            ]),
        ]]);
        $res->assertOk();
        $this->assertSame('SYNCED', $res->json('data.results.0.status'));

        $sale = Sale::firstOrFail();
        $this->assertDatabaseHas('lp_offline_audits', [
            'sale_id' => $sale->id,
            'type' => 'PROMO_VERSION_MISMATCH',
        ]);
    }

    public function test_catalog_carries_loyalty_snapshot(): void
    {
        $this->program(['offline_max_points' => 250]);
        app('loyalty.service')->manualAdjust($this->customer->id, 750, 'Opening');

        $promo = LpPromotion::create([
            'company_id' => $this->company->id,
            'name' => 'Coded Deal',
            'type' => 'PERCENTAGE_DISCOUNT',
            'status' => 'ACTIVE',
            'requires_code' => true,
            'conditions_json' => ['min_spend' => 10],
            'effects_json' => ['percent' => 15],
        ]);
        LpPromoCode::create([
            'company_id' => $this->company->id,
            'promotion_id' => $promo->id,
            'code' => 'SAVE15',
            'is_active' => true,
        ]);

        $res = $this->getJson('/api/pos/offline-catalog');
        $res->assertOk();

        $loyalty = $res->json('data.loyalty');
        $this->assertNotNull($loyalty);
        $this->assertSame(250, $loyalty['program']['offline_max_points']);
        $this->assertNotEmpty($loyalty['tiers']);
        $this->assertCount(1, $loyalty['promotions']);
        $this->assertSame('SAVE15', $loyalty['promo_codes'][0]['code']);

        // Customer balance rides the customer record
        $customers = collect($res->json('data.customers'));
        $cust = $customers->firstWhere('id', $this->customer->id);
        $this->assertNotNull($cust);
        $this->assertSame(750, (int) ($cust['loyalty_points'] ?? 0));
    }
}
