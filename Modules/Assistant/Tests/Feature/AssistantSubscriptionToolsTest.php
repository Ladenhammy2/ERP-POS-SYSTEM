<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Modules\Superadmin\Models\SaCoupon;
use Modules\Superadmin\Models\SaCouponRedemption;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaPayment;
use Modules\Superadmin\Models\SaSetting;
use Modules\Superadmin\Models\SaSubscription;
use Tests\TestCase;

class AssistantSubscriptionToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function package(array $extra = []): SaPackage
    {
        return SaPackage::create(array_merge([
            'name' => 'Pro', 'price' => 100, 'interval' => 'month',
            'trial_days' => 14, 'grace_days' => 3, 'is_active' => true, 'sort_order' => 1,
        ], $extra));
    }

    private function subscription(Company $company, SaPackage $package, array $extra = []): SaSubscription
    {
        return SaSubscription::create(array_merge([
            'company_id' => $company->id, 'package_id' => $package->id,
            'status' => SaSubscription::STATUS_ACTIVE,
            'starts_at' => now()->subMonth(), 'ends_at' => now()->addMonth(),
        ], $extra));
    }

    public function test_my_subscription_payload_explained(): void
    {
        [$actor, $company] = $this->context();
        $pkg = $this->package(['branch_limit' => 2, 'user_limit' => 5, 'product_limit' => null]);
        $this->subscription($company, $pkg);
        Branch::create(['company_id' => $company->id, 'name' => 'B1', 'is_active' => true]);

        $res = ToolCatalog::execute('my_subscription', [], $actor);
        $this->assertSame('live', $res['data']['status']);
        $this->assertSame('Pro', $res['data']['current_plan']['package']);
        $this->assertSame('month', $res['data']['current_plan']['interval']);
        // Usage vs limits — branch 1/2, user 1/5, product unlimited
        $this->assertSame(50, $res['data']['usage_vs_limits']['branch']['percent']);
        $this->assertTrue($res['data']['usage_vs_limits']['product']['unlimited']);
        $this->assertSame('USD', $res['data']['billing_currency']);
        $this->assertStringContainsString('NOT your company', $res['data']['currency_note']);
        $this->assertTrue($res['data']['packages'][0]['is_current_plan']);
        $this->assertTrue($res['data']['offline_payments_enabled']);
        $this->assertNotEmpty($res['data']['status_explained']);
    }

    public function test_status_semantics(): void
    {
        [$actor, $company] = $this->context();
        $pkg = $this->package(['grace_days' => 5]);

        $this->assertSame('none', ToolCatalog::execute('my_subscription', [], $actor)['data']['status']);

        $this->subscription($company, $pkg, ['status' => 'trial', 'ends_at' => null, 'trial_ends_at' => now()->addDays(7)]);
        $this->assertSame('trial', ToolCatalog::execute('my_subscription', [], $actor)['data']['status']);

        $sub = $this->subscription($company, $pkg, ['ends_at' => now()->subDay()]);
        $this->assertSame('grace', ToolCatalog::execute('my_subscription', [], $actor)['data']['status']);

        $sub->update(['status' => 'expired', 'ends_at' => now()->subDays(30)]);
        $this->assertSame('expired', ToolCatalog::execute('my_subscription', [], $actor)['data']['status']);

        // A pending checkout on top of a dead plan reads 'pending', not 'expired'.
        $this->subscription($company, $pkg, ['status' => 'pending', 'ends_at' => null]);
        $this->assertSame('pending', ToolCatalog::execute('my_subscription', [], $actor)['data']['status']);
    }

    public function test_coupon_preview_and_guards(): void
    {
        [$actor, $company] = $this->context();
        $pkg = $this->package(['price' => 200]);
        $coupon = SaCoupon::create(['code' => 'SAVE10', 'discount_type' => 'percent', 'amount' => 10, 'is_active' => true]);

        $res = ToolCatalog::execute('apply_subscription_coupon', ['code' => 'save10', 'package_id' => $pkg->id], $actor);
        $this->assertSame(20.0, (float) $res['data']['discount']);
        $this->assertSame(180.0, (float) $res['data']['total']);
        $this->assertFalse($res['data']['consumed']);
        $this->assertSame(0, (int) $coupon->fresh()->used_count); // preview never consumes

        $bad = ToolCatalog::execute('apply_subscription_coupon', ['code' => 'NOPE', 'package_id' => $pkg->id], $actor);
        $this->assertArrayHasKey('error', $bad);

        // Already-redeemed-by-this-company is reported before checkout.
        SaCouponRedemption::create(['coupon_id' => $coupon->id, 'company_id' => $company->id]);
        $burned = ToolCatalog::execute('apply_subscription_coupon', ['code' => 'SAVE10', 'package_id' => $pkg->id], $actor);
        $this->assertStringContainsString('already redeemed', $burned['error']);

        // Inactive package id is refused; a plain employee lacks the permission.
        $this->assertArrayHasKey('error', ToolCatalog::execute('apply_subscription_coupon', ['code' => 'SAVE10', 'package_id' => 9999], $actor));
        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $this->assertArrayHasKey('error', ToolCatalog::execute('my_subscription', [], $plain));
    }

    public function test_checkout_confirm_gated_and_supersedes(): void
    {
        Mail::fake();
        [$actor, $company] = $this->context();
        User::factory()->create(['is_superadmin' => true, 'status' => 'active']);
        $pkg = $this->package(['price' => 100]);
        $coupon = SaCoupon::create(['code' => 'HALF', 'discount_type' => 'fixed', 'amount' => 50, 'is_active' => true]);

        // An earlier pending attempt exists — it must be superseded.
        $oldSub = $this->subscription($company, $pkg, ['status' => 'pending', 'price_paid' => 100]);
        $oldPay = SaPayment::create(['subscription_id' => $oldSub->id, 'company_id' => $company->id, 'amount' => 100, 'method' => 'offline', 'status' => 'pending']);

        $preview = ToolCatalog::execute('subscription_checkout', ['package_id' => $pkg->id, 'coupon' => 'HALF', 'reference' => 'TX-1'], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data']);
        $this->assertStringContainsString('50', $preview['summary']); // coupon discount mentioned
        $this->assertStringContainsString('superseded', $preview['summary']);
        $this->assertSame('pending', $oldSub->fresh()->status); // nothing written yet

        $done = ToolCatalog::execute('subscription_checkout', ['package_id' => $pkg->id, 'coupon' => 'HALF', 'reference' => 'TX-1', 'confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done);

        $newSub = SaSubscription::where('company_id', $company->id)->where('status', 'pending')->latest('id')->first();
        $this->assertNotNull($newSub);
        $this->assertSame(50.0, (float) $newSub->price_paid);
        $this->assertSame('cancelled', $oldSub->fresh()->status);    // superseded
        $this->assertSame('rejected', $oldPay->fresh()->status);     // its payment auto-rejected
        $this->assertSame(1, (int) $coupon->fresh()->used_count);    // consumed atomically
        $this->assertDatabaseHas('sa_coupon_redemptions', ['coupon_id' => $coupon->id, 'company_id' => $company->id]);
        $this->assertDatabaseHas('sa_payments', ['subscription_id' => $newSub->id, 'status' => 'pending', 'reference' => 'TX-1']);
    }

    public function test_checkout_guards(): void
    {
        [$actor, $company] = $this->context();
        $pkg = $this->package();

        SaSetting::set('enable_offline_payment', '0');
        $off = ToolCatalog::execute('subscription_checkout', ['package_id' => $pkg->id], $actor);
        $this->assertStringContainsString('disabled', $off['error']);
        SaSetting::set('enable_offline_payment', '1');

        $this->assertArrayHasKey('error', ToolCatalog::execute('subscription_checkout', ['package_id' => 9999], $actor));
        $badCoupon = ToolCatalog::execute('subscription_checkout', ['package_id' => $pkg->id, 'coupon' => 'NOPE'], $actor);
        $this->assertStringContainsString('invalid', mb_strtolower($badCoupon['error']));

        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $plain->companies()->attach($company);
        $this->actingAs($plain);
        $this->assertArrayHasKey('error', ToolCatalog::execute('subscription_checkout', ['package_id' => $pkg->id], $plain));
    }

    public function test_pending_confirmation_and_guide(): void
    {
        [$actor] = $this->context();
        $pkg = $this->package();
        $preview = ToolCatalog::execute('subscription_checkout', ['package_id' => $pkg->id], $actor);
        $pending = ToolCatalog::pendingSubscriptionConfirmation($actor);
        $this->assertSame('subscription_checkout', $pending['tool']);
        $this->assertSame($preview['data']['confirm_token'], $pending['confirm_token']);

        $guide = ToolCatalog::execute('get_subscription_guide', [], $actor);
        $this->assertNotEmpty($guide['steps']);
        $this->assertSame('my.subscription', $guide['action']['key']);
        $this->assertStringContainsString('lock', mb_strtolower(implode(' ', $guide['steps'])));

        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $this->assertArrayNotHasKey('action', ToolCatalog::execute('get_subscription_guide', [], $plain));
    }
}
