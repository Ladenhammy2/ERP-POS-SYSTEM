<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Modules\Superadmin\Models\SaCoupon;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaPayment;
use Modules\Superadmin\Models\SaSubscription;
use Tests\TestCase;

class AssistantPlatformToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $super = User::factory()->create(['is_superadmin' => true, 'status' => 'active']);
        $super->companies()->attach($company);
        $this->actingAs($super);
        return [$super, $company];
    }

    private function package(array $extra = []): SaPackage
    {
        return SaPackage::create(array_merge([
            'name' => 'Pro', 'price' => 100, 'interval' => 'month',
            'trial_days' => 14, 'grace_days' => 3, 'is_active' => true, 'sort_order' => 1,
        ], $extra));
    }

    public function test_every_tool_refuses_non_owner(): void
    {
        [, $company] = $this->context();
        $member = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $member->companies()->attach($company);
        foreach (['platform_dashboard', 'platform_businesses', 'platform_subscriptions',
            'platform_payments', 'platform_packages', 'platform_coupons',
            'platform_affiliates', 'platform_settings'] as $tool) {
            $res = ToolCatalog::execute($tool, [], $member);
            $this->assertArrayHasKey('error', $res, "{$tool} must refuse a non-owner");
            $this->assertStringContainsString('owner', $res['error']);
        }
    }

    public function test_dashboard_returns_kpis(): void
    {
        [$super] = $this->context();
        Company::create(['name' => 'Other Co', 'is_active' => false]);
        $res = ToolCatalog::execute('platform_dashboard', [], $super);
        $this->assertArrayHasKey('data', $res);
        $this->assertSame(2, $res['data']['businesses_total']);
        $this->assertSame(1, $res['data']['businesses_suspended']);
        $this->assertArrayHasKey('revenue_total', $res['data']);
        $this->assertArrayHasKey('payments_pending', $res['data']);
        $this->assertArrayHasKey('expiring_in_7_days', $res['data']);
    }

    public function test_businesses_list_strips_gateway_configs(): void
    {
        [$super, $company] = $this->context();
        $company->forceFill([
            'email_gateway_config' => ['from_address' => 'a@b.co', 'password' => 'smtp-secret'],
            'sms_gateway_config' => ['endpoint' => 'https://gw.example', 'api_key' => 'sms-secret'],
        ])->save();
        Company::create(['name' => 'Suspended LLC', 'is_active' => false]);

        $res = ToolCatalog::execute('platform_businesses', [], $super);
        $this->assertArrayHasKey('table', $res);
        $names = collect($res['table']['rows'])->pluck('name')->all();
        $this->assertContains('Home Co', $names);
        $this->assertContains('Suspended LLC', $names);
        foreach ($res['table']['rows'] as $row) {
            $this->assertArrayNotHasKey('email_gateway_config', $row);
            $this->assertArrayNotHasKey('sms_gateway_config', $row);
        }
        // Status filter matches the page's own param.
        $suspended = ToolCatalog::execute('platform_businesses', ['status' => 'suspended'], $super);
        $this->assertSame(['Suspended LLC'], collect($suspended['table']['rows'])->pluck('name')->all());
    }

    public function test_subscriptions_and_payments_queues(): void
    {
        [$super, $company] = $this->context();
        $pkg = $this->package();
        $sub = SaSubscription::create([
            'company_id' => $company->id, 'package_id' => $pkg->id,
            'status' => SaSubscription::STATUS_ACTIVE,
            'starts_at' => now()->subMonth(), 'ends_at' => now()->addMonth(),
        ]);
        SaPayment::create([
            'subscription_id' => $sub->id, 'company_id' => $company->id,
            'amount' => 100, 'method' => 'offline', 'reference' => 'TX-77',
            'status' => SaPayment::STATUS_PENDING, 'proof_path' => 'proofs/x.pdf',
        ]);

        $subs = ToolCatalog::execute('platform_subscriptions', ['search' => 'Home'], $super);
        $this->assertSame('Home Co', $subs['table']['rows'][0]['company']['name'] ?? null);

        $queue = ToolCatalog::execute('platform_payments', [], $super);
        $this->assertCount(1, $queue['table']['rows']);
        $row = $queue['table']['rows'][0];
        $this->assertSame('pending', $row['status']);
        $this->assertTrue($row['has_proof']);
        $this->assertArrayNotHasKey('proof_path', $row);

        // Approved queue is empty for this fixture.
        $approved = ToolCatalog::execute('platform_payments', ['status' => 'approved'], $super);
        $this->assertCount(0, $approved['table']['rows']);
    }

    public function test_packages_coupons_affiliates_settings(): void
    {
        [$super] = $this->context();
        $this->package(['name' => 'Starter', 'price' => 25]);
        SaCoupon::create(['code' => 'SAVE10', 'discount_type' => 'percent', 'amount' => 10, 'is_active' => true]);

        $packages = ToolCatalog::execute('platform_packages', ['search' => 'Start'], $super);
        $this->assertSame('Starter', $packages['table']['rows'][0]['name']);
        $this->assertArrayHasKey('subscriptions_count', $packages['table']['rows'][0]);

        $coupons = ToolCatalog::execute('platform_coupons', [], $super);
        $this->assertSame('SAVE10', $coupons['table']['rows'][0]['code']);

        $affiliates = ToolCatalog::execute('platform_affiliates', [], $super);
        $this->assertArrayHasKey('table', $affiliates);

        $settings = ToolCatalog::execute('platform_settings', [], $super);
        $this->assertArrayHasKey('enable_offline_payment', $settings['data']);
        $this->assertArrayHasKey('billing_currency', $settings['data']);
    }

    public function test_guide_loads_and_names_the_write_boundary(): void
    {
        [$super] = $this->context();
        $res = ToolCatalog::execute('get_platform_guide', [], $super);
        $this->assertArrayHasKey('steps', $res);
        $this->assertStringContainsString('password', implode(' ', $res['steps']));
        $this->assertSame('superadmin', $res['action']['key'] ?? null);
    }
}
