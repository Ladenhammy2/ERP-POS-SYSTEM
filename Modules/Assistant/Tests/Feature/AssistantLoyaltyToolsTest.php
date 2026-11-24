<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Modules\LoyaltyPromotions\Models\LpLoyaltyAccount;
use Modules\LoyaltyPromotions\Models\LpLoyaltyLedger;
use Modules\LoyaltyPromotions\Models\LpLoyaltyProgram;
use Modules\LoyaltyPromotions\Models\LpLoyaltyTier;
use Modules\LoyaltyPromotions\Models\LpPromoCode;
use Modules\LoyaltyPromotions\Models\LpPromotion;
use Tests\TestCase;

class AssistantLoyaltyToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Loyalty Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    /** A non-admin user holding only the listed permission codes — no admin bypass. */
    private function scopedUser(Company $company, array $codes): User
    {
        static $n = 0;
        $n++;
        $role = Role::create(['name' => 'Scoped '.$n, 'code' => 'scoped'.$n, 'status' => 'active', 'company_id' => $company->id]);
        foreach ($codes as $code) {
            $perm = \App\Models\Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        return $user;
    }

    private function customer(string $name): Customer
    {
        return Customer::create(['name' => $name, 'is_active' => true]);
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertDatabaseMissing('lp_loyalty_ledger', ['notes' => 'should-never-exist']);
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    private function createPromotion(User $actor, array $extra = []): LpPromotion
    {
        $res = $this->confirm('create_promotion', array_merge([
            'name' => 'Weekend Special',
            'type' => 'PERCENTAGE_DISCOUNT',
            'discount_percent' => 10,
        ], $extra), $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        return LpPromotion::latest('id')->firstOrFail();
    }

    // ------------------------------------------------------------------

    public function test_adjust_points_previews_then_posts(): void
    {
        [$actor] = $this->context();
        $customer = $this->customer('Loyal Member');

        $preview = ToolCatalog::execute('adjust_loyalty_points', [
            'customer' => 'Loyal', 'points' => 250, 'reason' => 'Signup bonus',
        ], $actor);

        $this->assertTrue($preview['data']['awaiting_confirmation']);
        $this->assertSame(0, (int) $preview['data']['balance_before']);
        $this->assertSame(250, (int) $preview['data']['balance_after']);
        $this->assertSame(0, LpLoyaltyLedger::count(), 'preview must not write');

        $res = ToolCatalog::execute('adjust_loyalty_points', [
            'customer' => 'Loyal', 'points' => 250, 'reason' => 'Signup bonus',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);

        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $account = LpLoyaltyAccount::where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame(250, (int) $account->current_balance);
        $this->assertDatabaseHas('lp_loyalty_ledger', [
            'reason' => 'MANUAL_ADJUSTMENT', 'delta' => 250,
        ]);
    }

    public function test_adjust_points_negative_and_pending_arguments(): void
    {
        [$actor] = $this->context();
        $customer = $this->customer('Points Holder');
        LpLoyaltyAccount::create(['company_id' => session('current_company_id'), 'customer_id' => $customer->id, 'current_balance' => 500, 'lifetime_points' => 500]);

        $preview = ToolCatalog::execute('adjust_loyalty_points', [
            'customer' => 'Points Holder', 'points' => -50, 'reason' => 'Correction',
        ], $actor);
        $this->assertTrue($preview['data']['awaiting_confirmation']);

        $pending = ToolCatalog::pendingLoyaltyConfirmation($actor);
        $this->assertSame('adjust_loyalty_points', $pending['tool']);
        $this->assertSame($preview['data']['confirm_token'], $pending['arguments']['confirm_token']);
        $this->assertSame(-50, $pending['arguments']['points']);

        $res = ToolCatalog::execute('adjust_loyalty_points', $pending['arguments'], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame(450, (int) LpLoyaltyAccount::where('customer_id', $customer->id)->value('current_balance'));
    }

    public function test_create_promotion_maps_friendly_params(): void
    {
        [$actor] = $this->context();
        $product = \App\Models\POSbot\Product::create([
            'name' => 'Amoxicillin', 'sku' => 'AMX-1', 'type' => 'physical',
            'cost_price' => 5, 'selling_price' => 10, 'is_active' => true,
        ]);

        $res = $this->confirm('create_promotion', [
            'name' => 'Buy 2 Get 1',
            'type' => 'BOGO',
            'buy_quantity' => 2,
            'get_quantity' => 1,
            'get_discount_percent' => 100,
            'products' => ['AMX-1'],
            'min_spend' => 50,
            'requires_code' => true,
            'schedule_days' => ['sat', 'sun'],
            'ends_at' => '2026-12-31',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));

        $promo = LpPromotion::latest('id')->firstOrFail();
        $this->assertSame('BOGO', $promo->type);
        $this->assertSame(2, (int) $promo->conditions_json['buy_quantity']);
        $this->assertSame(50.0, (float) $promo->conditions_json['min_spend']);
        $this->assertSame([$product->id], $promo->conditions_json['product_ids']);
        $this->assertSame(1, (int) $promo->effects_json['get_quantity']);
        $this->assertSame(100.0, (float) $promo->effects_json['discount_percent']);
        $this->assertSame([6, 7], $promo->schedule_json['days']);
        $this->assertTrue($promo->requires_code);
    }

    public function test_update_promotion_merges_fields(): void
    {
        [$actor] = $this->context();
        $promo = $this->createPromotion($actor, ['min_spend' => 20]);

        $res = $this->confirm('update_promotion', [
            'promotion' => 'Weekend Special',
            'discount_percent' => 15,
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));

        $fresh = $promo->fresh();
        $this->assertSame(15.0, (float) $fresh->effects_json['percent']);
        $this->assertSame(20.0, (float) $fresh->conditions_json['min_spend'], 'unprovided fields keep their values');
        $this->assertSame(2, (int) $fresh->version);
    }

    public function test_delete_promotion_soft_deletes(): void
    {
        [$actor] = $this->context();
        $promo = $this->createPromotion($actor);

        $res = $this->confirm('delete_promotion', ['promotion' => 'Weekend Special'], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSoftDeleted('lp_promotions', ['id' => $promo->id]);
    }

    public function test_promo_code_lifecycle(): void
    {
        [$actor] = $this->context();
        $this->createPromotion($actor);

        $res = $this->confirm('create_promo_code', [
            'promotion' => 'Weekend Special', 'code' => 'SAVE10', 'single_use' => true,
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $code = LpPromoCode::where('code', 'SAVE10')->firstOrFail();
        $this->assertTrue($code->single_use);

        $res = $this->confirm('update_promo_code', [
            'code' => 'SAVE10', 'is_active' => false, 'max_redemptions' => 5,
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertFalse((bool) $code->fresh()->is_active);
        $this->assertSame(5, (int) $code->fresh()->max_redemptions);

        $res = $this->confirm('delete_promo_code', ['code' => 'SAVE10'], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertDatabaseMissing('lp_promo_codes', ['code' => 'SAVE10']);
    }

    public function test_bulk_promo_codes(): void
    {
        [$actor] = $this->context();
        $this->createPromotion($actor);

        $res = $this->confirm('create_promo_code', [
            'promotion' => 'Weekend Special', 'bulk' => true, 'count' => 5, 'prefix' => 'WK',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame(5, LpPromoCode::count());
        $this->assertStringStartsWith('WK', LpPromoCode::first()->code);
    }

    public function test_update_loyalty_program_merges_current_values(): void
    {
        [$actor, $company] = $this->context();
        LpLoyaltyProgram::create([
            'company_id' => $company->id, 'is_active' => true, 'program_name' => 'Rewards',
            'earn_rate' => 1.0, 'point_value' => 0.01, 'min_points_to_redeem' => 100,
            'max_discount_percentage' => 100, 'expiry_months' => 12, 'rounding_rule' => 'ROUND',
        ]);

        $res = $this->confirm('update_loyalty_program', ['earn_rate' => 2.5], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));

        $program = LpLoyaltyProgram::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
        $this->assertSame(2.5, (float) $program->earn_rate);
        $this->assertSame(0.01, (float) $program->point_value, 'unprovided fields keep live values');
        $this->assertSame('Rewards', $program->program_name);
    }

    public function test_loyalty_tier_crud(): void
    {
        [$actor] = $this->context();

        $res = $this->confirm('create_loyalty_tier', [
            'name' => 'Diamond', 'threshold' => 10000, 'earn_multiplier' => 3, 'priority' => 5,
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $tier = LpLoyaltyTier::where('name', 'Diamond')->firstOrFail();
        $this->assertSame(3.0, (float) $tier->earn_multiplier);

        $res = $this->confirm('update_loyalty_tier', ['tier' => 'Diamond', 'earn_multiplier' => 4], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame(4.0, (float) $tier->fresh()->earn_multiplier);

        $res = $this->confirm('delete_loyalty_tier', ['tier' => 'Diamond'], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertDatabaseMissing('lp_loyalty_tiers', ['name' => 'Diamond']);
    }

    public function test_list_accounts_and_codes(): void
    {
        [$actor] = $this->context();
        $customer = $this->customer('Account Holder');
        LpLoyaltyAccount::create(['company_id' => session('current_company_id'), 'customer_id' => $customer->id, 'current_balance' => 300]);
        $this->createPromotion($actor);
        $this->confirm('create_promo_code', ['promotion' => 'Weekend Special', 'code' => 'LIST1'], $actor);

        $accounts = ToolCatalog::execute('list_loyalty_accounts', [], $actor);
        $this->assertArrayNotHasKey('error', $accounts, json_encode($accounts));
        $this->assertStringContainsString('Account Holder', json_encode($accounts));

        $codes = ToolCatalog::execute('list_promo_codes', ['promotion' => 'Weekend'], $actor);
        $this->assertArrayNotHasKey('error', $codes, json_encode($codes));
        $this->assertStringContainsString('LIST1', json_encode($codes));
    }

    public function test_permission_gate_denies_writes_without_manage(): void
    {
        [, $company] = $this->context();
        $customer = $this->customer('No Perm');
        $viewer = $this->scopedUser($company, ['sales.view']);

        $res = ToolCatalog::execute('adjust_loyalty_points', [
            'customer' => 'No Perm', 'points' => 100, 'reason' => 'Test',
        ], $viewer);
        $this->assertArrayHasKey('error', $res);
        $this->assertSame(0, LpLoyaltyLedger::count());
    }

    public function test_loyalty_view_can_read_but_not_write(): void
    {
        [, $company] = $this->context();
        $viewer = $this->scopedUser($company, ['loyalty.view']);

        $this->assertArrayNotHasKey('error', ToolCatalog::execute('list_promotions', [], $viewer));
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('loyalty_liability_report', [], $viewer));

        $res = ToolCatalog::execute('create_promotion', ['name' => 'X', 'type' => 'FIXED_DISCOUNT', 'discount_amount' => 5], $viewer);
        $this->assertArrayHasKey('error', $res);
        $this->assertSame(0, LpPromotion::count());

        $res = ToolCatalog::execute('adjust_loyalty_points', ['customer' => 'x', 'points' => 5, 'reason' => 'nope'], $viewer);
        $this->assertArrayHasKey('error', $res);
    }

    // ------------------------------------------------------------------
    // Sync audits — offline discrepancy review
    // ------------------------------------------------------------------

    private function audit(array $over = []): \Modules\LoyaltyPromotions\Models\LpOfflineAudit
    {
        return \Modules\LoyaltyPromotions\Models\LpOfflineAudit::create(array_merge([
            'company_id' => Company::first()->id,
            'device_id' => 'TILL-07',
            'offline_ref' => 'OFF-T7-001',
            'type' => 'TOTAL_DISCREPANCY',
            'details_json' => ['client_total' => 100, 'server_total' => 95],
            'status' => 'FLAGGED',
        ], $over));
    }

    public function test_sync_audits_lists_flags_in_english(): void
    {
        [$actor, $company] = $this->context();
        $cust = $this->customer('Walked Off');
        $sale = \App\Models\POSbot\Sale::create([
            'company_id' => $company->id, 'invoice_no' => 'INV-AUD-1',
            'customer_id' => $cust->id, 'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED', 'payment_status' => 'PAID',
            'grand_total' => 95, 'created_by' => $actor->id,
        ]);

        $this->audit(['sale_id' => $sale->id]);
        $this->audit([
            'type' => 'SINGLE_USE_REUSED', 'status' => 'RESOLVED',
            'details_json' => ['code' => 'SAVE10', 'redemptions_count' => 2],
        ]);

        $res = ToolCatalog::execute('loyalty_sync_audits', [], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertStringContainsString('2 sync audit(s)', $res['summary']);
        $this->assertStringContainsString('total drifted', $res['summary']);
        $this->assertStringContainsString('single-use code reused', $res['summary']);
        $flat = json_encode($res);
        $this->assertStringContainsString('INV-AUD-1', $flat);
        $this->assertStringContainsString('TILL-07', $flat);
        // raw backend codes never leak
        foreach (['TOTAL_DISCREPANCY', 'SINGLE_USE_REUSED', 'details_json', 'client_total', 'server_total', 'sale_id', 'offline_ref', 'details_json', 'promo_code_id', 'lp_offline_audits'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat, "banned '{$banned}' leaked");
        }
    }

    public function test_sync_audits_status_filter_and_detail_translation(): void
    {
        [$actor, $company] = $this->context();
        $cust = $this->customer('Over Drawn');
        $this->audit([
            'type' => 'POINTS_OVERDRAFT', 'status' => 'FLAGGED',
            'details_json' => ['customer_id' => $cust->id, 'balance' => -50, 'points_redeemed' => 300],
        ]);
        $this->audit(['type' => 'TOTAL_DISCREPANCY', 'status' => 'REVIEWED']);

        // resolved-only filter returns just the resolved row
        $res = ToolCatalog::execute('loyalty_sync_audits', ['status' => 'resolved'], $actor);
        $this->assertStringContainsString('No resolved sync audits', $res['summary']);

        $res = ToolCatalog::execute('loyalty_sync_audits', ['status' => 'flagged'], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('points overdraft', $flat);
        $this->assertStringContainsString('Over Drawn', $flat);   // customer resolved to a name
        $this->assertStringContainsString('-50', $flat);
        $this->assertStringNotContainsString('REVIEWED', $flat); // reviewed row filtered out
        $this->assertStringNotContainsString('POINTS_OVERDRAFT', $flat);

        // bad status refused in English
        $res = ToolCatalog::execute('loyalty_sync_audits', ['status' => 'bogus'], $actor);
        $this->assertStringContainsString('Unknown audit state', $res['summary']);
    }

    public function test_sync_audits_permission_gate(): void
    {
        [, $company] = $this->context();
        $viewer = $this->scopedUser($company, ['loyalty.view']);
        $none = $this->scopedUser($company, ['sales.view']); // holds a grant, just not loyalty.view

        $res = ToolCatalog::execute('loyalty_sync_audits', [], $viewer);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));

        $res = ToolCatalog::execute('loyalty_sync_audits', [], $none);
        $this->assertArrayHasKey('error', $res);
    }

    public function test_sync_audits_empty_state(): void
    {
        [$actor] = $this->context();
        $res = ToolCatalog::execute('loyalty_sync_audits', [], $actor);
        $this->assertStringContainsString('synced clean', $res['summary']);
    }

    // ------------------------------------------------------------------
    // Resolve audit — write behind confirm_token
    // ------------------------------------------------------------------

    public function test_resolve_audit_previews_then_marks_resolved(): void
    {
        [$actor, $company] = $this->context();
        $sale = \App\Models\POSbot\Sale::create([
            'company_id' => $company->id, 'invoice_no' => 'INV-RES-9',
            'sale_date' => now()->toDateString(), 'status' => 'COMPLETED',
            'payment_status' => 'PAID', 'grand_total' => 95, 'created_by' => $actor->id,
        ]);
        $audit = $this->audit(['sale_id' => $sale->id]);

        // preview — records nothing
        $preview = ToolCatalog::execute('resolve_loyalty_audit', [
            'audit' => 'INV-RES-9', 'status' => 'resolved', 'note' => 'checked the till tape',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'], json_encode($preview));
        $this->assertStringContainsString('total drifted', $preview['summary']);
        $this->assertStringContainsString('as resolved', $preview['summary']);
        $this->assertSame('FLAGGED', $audit->fresh()->status);

        // confirm — the real controller runs
        $res = ToolCatalog::execute('resolve_loyalty_audit', [
            'audit' => 'INV-RES-9', 'status' => 'resolved', 'note' => 'checked the till tape',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertStringContainsString('closed', $res['summary']);
        $fresh = $audit->fresh();
        $this->assertSame('RESOLVED', $fresh->status);
        $this->assertSame('checked the till tape', $fresh->details_json['resolution_note']);
        $this->assertSame($actor->name, $fresh->details_json['resolved_by']);

        // already resolved — refuses without touching
        $res = ToolCatalog::execute('resolve_loyalty_audit', [
            'audit' => 'INV-RES-9', 'status' => 'resolved',
        ], $actor);
        $this->assertStringContainsString('already resolved', $res['summary']);
    }

    public function test_resolve_audit_by_offline_ref_and_ordinal(): void
    {
        [$actor] = $this->context();
        $a1 = $this->audit(['offline_ref' => 'OFF-T7-111']);
        $a2 = $this->audit(['offline_ref' => 'OFF-T7-222']);
        \Modules\LoyaltyPromotions\Models\LpOfflineAudit::where('id', $a2->id)
            ->update(['created_at' => now()->addMinute()]); // a2 = newest flagged

        // by offline reference
        $res = $this->confirm('resolve_loyalty_audit', [
            'audit' => 'OFF-T7-111', 'status' => 'reviewed', 'note' => 'seen it',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame('REVIEWED', $a1->fresh()->status);
        $this->assertSame('FLAGGED', $a2->fresh()->status);

        // by position — "first" = newest flagged
        $res = $this->confirm('resolve_loyalty_audit', [
            'audit' => 'first', 'status' => 'resolved',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame('RESOLVED', $a2->fresh()->status);
    }

    public function test_resolve_audit_guards_and_english(): void
    {
        [$actor] = $this->context();
        $this->audit(['offline_ref' => 'OFF-X-1']);

        // bad status refused before any token
        $res = ToolCatalog::execute('resolve_loyalty_audit', [
            'audit' => 'OFF-X-1', 'status' => 'delete',
        ], $actor);
        $this->assertStringContainsString('reviewed', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // unknown audit
        $res = ToolCatalog::execute('resolve_loyalty_audit', [
            'audit' => 'INV-NOPE', 'status' => 'resolved',
        ], $actor);
        $this->assertStringContainsString('No sync audit', $res['summary']);

        // wrong token → re-preview, no write
        $res = ToolCatalog::execute('resolve_loyalty_audit', [
            'audit' => 'OFF-X-1', 'status' => 'resolved', 'confirm_token' => 'bogus-token',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $res['data']);
        $this->assertTrue($res['data']['token_rejected']);
        $this->assertSame('FLAGGED', \Modules\LoyaltyPromotions\Models\LpOfflineAudit::first()->status);

        // banned backend terms never leak
        $flat = json_encode($res);
        foreach (['REVIEWED', 'RESOLVED', 'FLAGGED', 'details_json', 'resolution_note', 'resolved_by', 'resolved_at', 'lp_offline_audits', 'audit_id'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat, "banned '{$banned}' leaked");
        }
    }

    public function test_resolve_audit_permission_gate(): void
    {
        [, $company] = $this->context();
        $this->audit();
        $viewer = $this->scopedUser($company, ['loyalty.view']);

        $res = ToolCatalog::execute('resolve_loyalty_audit', [
            'audit' => 'first', 'status' => 'resolved',
        ], $viewer);
        $this->assertArrayHasKey('error', $res);
        $this->assertSame('FLAGGED', \Modules\LoyaltyPromotions\Models\LpOfflineAudit::first()->status);
    }

    // ------------------------------------------------------------------
    // Validate promo code — the till's own check
    // ------------------------------------------------------------------

    private function promoCode(string $code, array $over = []): LpPromoCode
    {
        $promo = $over['promotion'] ?? $this->createPromotion(\App\Models\User::first());
        unset($over['promotion']);
        return LpPromoCode::create(array_merge([
            'company_id' => Company::first()->id,
            'promotion_id' => $promo->id,
            'code' => $code,
            'is_active' => true,
        ], $over));
    }

    public function test_validate_promo_code_valid_verdict(): void
    {
        [$actor] = $this->context();
        $this->promoCode('SAVE10');

        $res = ToolCatalog::execute('validate_promo_code', ['code' => 'save10'], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertStringContainsString('SAVE10 works', $res['summary']);
        $this->assertStringContainsString('Weekend Special', $res['summary']);
        $flat = json_encode($res);
        foreach (['promotion_id', 'conditions_json', 'effects_json', 'redemptions_count', 'PERCENTAGE_DISCOUNT', 'lp_promo_codes'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat, "banned '{$banned}' leaked");
        }
    }

    public function test_validate_promo_code_declines_in_english(): void
    {
        [$actor] = $this->context();
        $promo = $this->createPromotion($actor);
        LpPromoCode::create([
            'company_id' => Company::first()->id, 'promotion_id' => $promo->id,
            'code' => 'GONE', 'is_active' => true,
            'expires_at' => now()->subDay(),
        ]);
        LpPromoCode::create([
            'company_id' => Company::first()->id, 'promotion_id' => $promo->id,
            'code' => 'SPENT', 'is_active' => true,
            'single_use' => true, 'redemptions_count' => 1,
        ]);

        $res = ToolCatalog::execute('validate_promo_code', ['code' => 'GONE'], $actor);
        $this->assertStringContainsString('declined', $res['summary']);
        $this->assertStringContainsString('expired', $res['summary']);

        $res = ToolCatalog::execute('validate_promo_code', ['code' => 'SPENT'], $actor);
        $this->assertStringContainsString('declined', $res['summary']);
        $this->assertStringContainsString('already been redeemed', $res['summary']);

        // unknown code
        $res = ToolCatalog::execute('validate_promo_code', ['code' => 'NOSUCH'], $actor);
        $this->assertStringContainsString('declined', $res['summary']);
        $this->assertStringContainsString('invalid promotion code', $res['summary']);
    }

    public function test_validate_promo_code_customer_lock(): void
    {
        [$actor] = $this->context();
        $promo = $this->createPromotion($actor);
        $owner = $this->customer('Code Owner');
        $other = $this->customer('Someone Else');
        LpPromoCode::create([
            'company_id' => Company::first()->id, 'promotion_id' => $promo->id,
            'code' => 'VIP20', 'is_active' => true, 'customer_id' => $owner->id,
        ]);

        // no customer named — told to name one
        $res = ToolCatalog::execute('validate_promo_code', ['code' => 'VIP20'], $actor);
        $this->assertStringContainsString('declined', $res['summary']);
        $this->assertStringContainsString('locked to a specific customer', $res['summary']);

        // wrong customer
        $res = ToolCatalog::execute('validate_promo_code', ['code' => 'VIP20', 'customer' => 'Someone Else'], $actor);
        $this->assertStringContainsString('declined', $res['summary']);

        // the owner — works
        $res = ToolCatalog::execute('validate_promo_code', ['code' => 'VIP20', 'customer' => 'Code Owner'], $actor);
        $this->assertStringContainsString('works for Code Owner', $res['summary']);
    }

    public function test_validate_promo_code_permission_gate(): void
    {
        [, $company] = $this->context();
        $viewer = $this->scopedUser($company, ['loyalty.view']);
        $none = $this->scopedUser($company, ['sales.view']);

        $this->assertArrayNotHasKey('error', ToolCatalog::execute('validate_promo_code', ['code' => 'X'], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('validate_promo_code', ['code' => 'X'], $none));
    }

    // ------------------------------------------------------------------
    // Get promotion — the full card
    // ------------------------------------------------------------------

    public function test_get_promotion_full_card_in_english(): void
    {
        [$actor, $company] = $this->context();
        $tier = LpLoyaltyTier::create([
            'company_id' => $company->id, 'name' => 'Gold', 'priority' => 2,
            'min_lifetime_points' => 500, 'earn_multiplier' => 1.5,
        ]);
        $promo = $this->createPromotion($actor, [
            'name' => 'Members Weekend', 'exclusive' => true,
            'starts_at' => now()->subWeek()->toDateString(),
            'ends_at' => now()->addWeek()->toDateString(),
            'max_redemptions' => 50, 'min_tier' => 'Gold',
            'schedule_days' => ['sat', 'sun'],
            'schedule_hours' => [['start' => '09:00', 'end' => '21:00']],
        ]);
        LpPromoCode::create([
            'company_id' => $company->id, 'promotion_id' => $promo->id,
            'code' => 'WKND', 'is_active' => true, 'redemptions_count' => 3,
        ]);

        $res = ToolCatalog::execute('get_promotion', ['promotion' => 'Members Weekend'], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $flat = json_encode($res);
        $this->assertStringContainsString('Members Weekend', $flat);
        $this->assertStringContainsString('10% off', $flat);            // rule
        $this->assertStringContainsString('Gold', $flat);             // tier gate as a name
        $this->assertStringContainsString('Sat, Sun', $flat);         // days translated
        $this->assertStringContainsString('09:00', $flat);            // hours window
        $this->assertStringContainsString('21:00', $flat);
        $this->assertStringContainsString('of 50 total redemptions', $flat); // cap
        $this->assertStringContainsString('exclusive', $flat);
        $this->assertStringContainsString('WKND', $flat);             // the code row
        foreach (['PERCENTAGE_DISCOUNT', 'schedule_json', 'scope_json', 'effects_json',
                  'min_tier_id', 'max_per_customer', 'promotion_id', 'lp_promotions'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat, "banned '{$banned}' leaked");
        }
    }

    public function test_get_promotion_miss_and_permission(): void
    {
        [$actor, $company] = $this->context();
        $this->createPromotion($actor, ['name' => 'Alpha Offer']);
        $this->createPromotion($actor, ['name' => 'Alpha Deal']);

        // ambiguous → names listed
        $res = ToolCatalog::execute('get_promotion', ['promotion' => 'Alpha'], $actor);
        $this->assertStringContainsString('which one', $res['summary']);
        $this->assertStringContainsString('Alpha Offer', $res['summary']);

        // no match
        $res = ToolCatalog::execute('get_promotion', ['promotion' => 'ZZZ-Nothing'], $actor);
        $this->assertStringContainsString('No promotion', $res['summary']);

        // permission
        $viewer = $this->scopedUser($company, ['loyalty.view']);
        $none = $this->scopedUser($company, ['sales.view']);
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('get_promotion', ['promotion' => 'Alpha Offer'], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('get_promotion', ['promotion' => 'Alpha Offer'], $none));
    }
}
