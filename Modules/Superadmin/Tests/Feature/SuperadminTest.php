<?php

namespace Modules\Superadmin\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Modules\Superadmin\Jobs\SendEmail;
use Modules\Superadmin\Models\SaAffiliate;
use Modules\Superadmin\Models\SaCommission;
use Modules\Superadmin\Models\SaCompanyMeta;
use Modules\Superadmin\Models\SaCoupon;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaPayment;
use Modules\Superadmin\Models\SaReferral;
use Modules\Superadmin\Models\SaSetting;
use Modules\Superadmin\Models\SaSubscription;
use Modules\Superadmin\Services\SubscriptionGate;
use Modules\Superadmin\Services\SubscriptionService;
use Tests\TestCase;

class SuperadminTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name = 'Test Co'): Company
    {
        return Company::create(['name' => $name, 'is_active' => true, 'default_currency_code' => 'USD']);
    }

    private function makeSuperadmin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_superadmin' => true]);
    }

    /** Tenant admin — full permissions inside its own company only. */
    private function makeTenantAdmin(Company $company): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return $user;
    }

    private function makePackage(array $attrs = []): SaPackage
    {
        return SaPackage::create(array_merge([
            'name' => 'Test ' . uniqid(), 'price' => 50, 'interval' => 'month',
            'trial_days' => 14, 'grace_days' => 0, 'is_active' => true,
        ], $attrs));
    }

    private function subscribe(Company $company, SaPackage $package, array $attrs = []): SaSubscription
    {
        return SaSubscription::create(array_merge([
            'company_id' => $company->id,
            'package_id' => $package->id,
            'status' => SaSubscription::STATUS_ACTIVE,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ], $attrs));
    }

    // ─── Access gates ───────────────────────────────────────────────

    public function test_tenant_admin_cannot_access_superadmin_console(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);

        $this->actingAs($admin)
            ->getJson('superadmin/api/businesses')
            ->assertStatus(403);

        $this->actingAs($admin)
            ->getJson('superadmin/api/dashboard')
            ->assertStatus(403);
    }

    public function test_superadmin_can_access_console(): void
    {
        $this->makeCompany('A'); $this->makeCompany('B');
        $superadmin = $this->makeSuperadmin();

        $this->actingAs($superadmin)
            ->getJson('superadmin/api/businesses')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($superadmin)
            ->getJson('superadmin/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.businesses_total', 2);
    }

    // ─── Tenant scoping (core changes) ──────────────────────────────

    public function test_tenant_admin_sees_only_own_company(): void
    {
        $own = $this->makeCompany('Mine');
        $other = $this->makeCompany('Theirs');
        $admin = $this->makeTenantAdmin($own);

        $response = $this->actingAs($admin)->getJson('api/companies');
        $ids = collect($response->json('data'))->pluck('id');

        $this->assertContains($own->id, $ids);
        $this->assertNotContains($other->id, $ids);

        // Cannot switch into a foreign tenant either
        $this->actingAs($admin)
            ->postJson("api/company/switch/{$other->id}")
            ->assertStatus(403);
    }

    public function test_superadmin_sees_all_companies(): void
    {
        $a = $this->makeCompany('A'); $b = $this->makeCompany('B');
        $superadmin = $this->makeSuperadmin();

        $ids = collect($this->actingAs($superadmin)->getJson('api/companies')->json('data'))->pluck('id');
        $this->assertContains($a->id, $ids);
        $this->assertContains($b->id, $ids);
    }

    // ─── Packages + subscription lifecycle ──────────────────────────

    public function test_checkout_creates_pending_subscription_and_payment(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage(['price' => 100]);

        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id])
            ->assertCreated();

        $this->assertDatabaseHas('sa_subscriptions', [
            'company_id' => $company->id,
            'package_id' => $package->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('sa_payments', [
            'company_id' => $company->id,
            'amount' => 100,
            'status' => 'pending',
        ]);
    }

    public function test_payment_approval_activates_subscription(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $superadmin = $this->makeSuperadmin();
        $package = $this->makePackage(['price' => 100, 'interval' => 'month']);

        $this->actingAs($admin)->postJson('superadmin/api/my/checkout', ['package_id' => $package->id]);
        $payment = SaPayment::firstOrFail();

        $this->actingAs($superadmin)
            ->postJson("superadmin/api/payments/{$payment->id}/approve")
            ->assertOk();

        $sub = SaSubscription::firstOrFail();
        $this->assertSame('active', $sub->status);
        $this->assertTrue($sub->isLive());
        $this->assertSame('approved', $payment->fresh()->status);
    }

    public function test_approved_payment_credits_referrer_commission(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $superadmin = $this->makeSuperadmin();
        $affiliate = SaAffiliate::create([
            'user_id' => $superadmin->id, 'code' => 'PARTNER1', 'commission_rate' => 20, 'is_active' => true,
        ]);
        SaReferral::create(['affiliate_id' => $affiliate->id, 'company_id' => $company->id]);

        $package = $this->makePackage(['price' => 200]);
        $this->actingAs($admin)->postJson('superadmin/api/my/checkout', ['package_id' => $package->id]);
        $payment = SaPayment::firstOrFail();

        $this->actingAs($superadmin)->postJson("superadmin/api/payments/{$payment->id}/approve");

        $commission = SaCommission::firstOrFail();
        $this->assertSame($affiliate->id, $commission->affiliate_id);
        $this->assertEquals(40.0, (float) $commission->amount);
    }

    // ─── Limits + expiry enforcement ────────────────────────────────

    public function test_branch_limit_blocks_creation(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage(['branch_limit' => 1]);
        $this->subscribe($company, $package);
        Branch::create(['name' => 'HQ', 'company_id' => $company->id]);

        $this->actingAs($admin)
            ->postJson('api/branches', ['name' => 'Second'])
            ->assertStatus(402)
            ->assertJsonPath('code', 'package_limit_reached');
    }

    public function test_expired_subscription_blocks_writes(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage(['grace_days' => 0]);
        $this->subscribe($company, $package, ['ends_at' => now()->subDay()]);

        $this->actingAs($admin)
            ->postJson('api/branches', ['name' => 'X'])
            ->assertStatus(402)
            ->assertJsonPath('code', 'subscription_expired');
    }

    public function test_grace_period_still_allows_writes(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage(['grace_days' => 5]);
        $this->subscribe($company, $package, ['ends_at' => now()->subDay()]);

        // Reads and writes both proceed while inside the grace window
        $service = app(SubscriptionService::class);
        $this->assertSame('grace', $service->effectiveStatus($company->id));
        $this->assertTrue($service->writable($company->id));
    }

    public function test_suspended_company_is_blocked(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $company->update(['is_active' => false]);

        $this->actingAs($admin)
            ->postJson('api/branches', ['name' => 'X'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'company_suspended');

        $this->actingAs($admin)
            ->getJson('api/companies')
            ->assertStatus(403);
    }

    public function test_suspended_company_page_load_shows_suspension_view(): void
    {
        $company = $this->makeCompany('Suspended Biz');
        $admin = $this->makeTenantAdmin($company);
        SaSetting::set('support_email', 'help@platform.test');
        SaSetting::set('support_phone', '+15551234567');
        $company->update(['is_active' => false]);

        // Browser page load (Accept: text/html) → suspension view with contacts
        $response = $this->actingAs($admin)->get('/');
        $response->assertStatus(403);
        $this->assertStringContainsString('Account Suspended', $response->getContent());
        $this->assertStringContainsString('help@platform.test', $response->getContent());
        $this->assertStringContainsString('+15551234567', $response->getContent());
        $this->assertStringContainsString('Suspended Biz', $response->getContent());

        // Logout remains reachable while suspended
        $this->actingAs($admin)->postJson('api/logout')->assertOk();
    }

    // ─── Module gating filter ───────────────────────────────────────

    public function test_package_enabled_modules_filters_module_list(): void
    {
        $company = $this->makeCompany();
        $package = $this->makePackage(['enabled_modules' => ['Crm']]);
        $this->subscribe($company, $package);

        $gate = app(SubscriptionGate::class);
        $filtered = $gate->filterEnabled(['Crm', 'Accounting', 'Superadmin'], $company->id);

        $this->assertSame(['Crm', 'Superadmin'], $filtered);
    }

    // ─── Registration ───────────────────────────────────────────────

    public function test_public_registration_creates_tenant_owner_and_trial(): void
    {
        $package = $this->makePackage(['trial_days' => 14]);

        $this->postJson('superadmin/api/register', [
            'company_name' => 'New Biz',
            'first_name' => 'Owner',
            'last_name' => 'One',
            'email' => 'owner@newbiz.test',
            'password' => 'Secret1234',
            'password_confirmation' => 'Secret1234',
            'package_id' => $package->id,
        ])->assertCreated();

        $company = Company::where('name', 'New Biz')->firstOrFail();
        $user = User::where('email', 'owner@newbiz.test')->firstOrFail();

        $this->assertFalse((bool) $user->is_superadmin);
        $this->assertSame('Owner One', $user->name);
        $this->assertTrue($user->companies->contains($company));
        $this->assertSame($user->id, SaCompanyMeta::where('company_id', $company->id)->value('owner_user_id'));
        $this->assertTrue(Auth::check());

        $sub = SaSubscription::where('company_id', $company->id)->firstOrFail();
        $this->assertSame('trial', $sub->status);
        $this->assertTrue($sub->isLive());
    }

    public function test_registration_wizard_provisions_full_tenant(): void
    {
        Queue::fake();
        $package = $this->makePackage();
        Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);

        $this->post('superadmin/api/register', [
            // step 1 — business details
            'company_name' => 'Full Co',
            'start_date' => '2024-01-15',
            'currency_code' => 'USD',
            'website' => 'https://fullco.test',
            'phone' => '+1 555 0100',
            'alternate_phone' => '+1 555 0199',
            'country' => 'United States',
            'state' => 'CA',
            'city' => 'San Diego',
            'postal_code' => '92101',
            'landmark' => 'Suite 5, Main St',
            'timezone' => 'America/Los_Angeles',
            // step 2 — business settings
            'tax_label_1' => 'VAT',
            'tax_number' => 'VAT-123',
            'tax_label_2' => 'CST',
            'tax_number_2' => 'CST-456',
            'fy_start_month' => 4,
            'stock_accounting_method' => 'fifo',
            'default_profit_percent' => 25,
            // step 3 — owner
            'prefix' => 'Dr',
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'username' => 'janesmith',
            'email' => 'jane@fullco.test',
            'password' => 'Secret1234',
            'password_confirmation' => 'Secret1234',
            'package_id' => $package->id,
        ])->assertCreated();

        $company = Company::where('name', 'Full Co')->firstOrFail();
        $this->assertSame('USD', $company->default_currency_code);
        $this->assertSame('America/Los_Angeles', $company->timezone);
        $this->assertSame('VAT-123', $company->tax_number);
        $this->assertSame('San Diego', $company->city);
        $this->assertSame('25.0000', (string) $company->default_retail_profit_percent);
        $this->assertSame('04', $company->fiscal_year_start->format('m'));

        // Head-office branch created from step-1 address
        $this->assertDatabaseHas('branches', [
            'company_id' => $company->id,
            'is_head_office' => true,
            'city' => 'San Diego',
        ]);

        $user = User::where('email', 'jane@fullco.test')->firstOrFail();
        $this->assertSame('Dr Jane Smith', $user->name);
        $this->assertSame('janesmith', $user->username);

        // Wizard extras parked in registration_data
        $meta = SaCompanyMeta::where('company_id', $company->id)->firstOrFail();
        $this->assertSame('2024-01-15', $meta->registration_data['start_date']);
        $this->assertSame('fifo', $meta->registration_data['stock_accounting_method']);
        $this->assertSame('CST-456', $meta->registration_data['tax_number_2']);
        $this->assertSame(4, $meta->registration_data['fy_start_month']);

        // Welcome email queued for the owner
        Queue::assertPushed(SendEmail::class, fn ($job) => $job->email === 'jane@fullco.test');
    }

    public function test_register_options_endpoint_is_public(): void
    {
        $this->makePackage();

        $res = $this->getJson('superadmin/api/register/options');
        $res->assertOk()->assertJsonStructure(['currencies', 'packages']);
        $this->assertNotEmpty($res->json('packages'));
    }

    public function test_registration_rejects_duplicate_username_and_bad_timezone(): void
    {
        User::factory()->create(['username' => 'taken']);

        $this->postJson('superadmin/api/register', [
            'company_name' => 'Dup Co', 'first_name' => 'A',
            'username' => 'taken',
            'email' => 'dup@co.test',
            'password' => 'Secret1234', 'password_confirmation' => 'Secret1234',
        ])->assertJsonValidationErrors('username');

        $this->postJson('superadmin/api/register', [
            'company_name' => 'Dup Co', 'first_name' => 'A',
            'timezone' => 'Not/AZone',
            'email' => 'dup2@co.test',
            'password' => 'Secret1234', 'password_confirmation' => 'Secret1234',
        ])->assertJsonValidationErrors('timezone');
    }

    public function test_registration_uploads_logo(): void
    {
        Storage::fake('public');
        $package = $this->makePackage();

        $file = \Illuminate\Http\UploadedFile::fake()->image('logo.png', 100, 100);

        $this->post('superadmin/api/register', [
            'company_name' => 'Logo Co',
            'first_name' => 'Logo',
            'email' => 'logo@co.test',
            'password' => 'Secret1234',
            'password_confirmation' => 'Secret1234',
            'package_id' => $package->id,
            'logo' => $file,
        ])->assertCreated();

        $company = Company::where('name', 'Logo Co')->firstOrFail();
        $raw = $company->getRawOriginal('logo_path'); // accessor returns a URL
        $this->assertNotNull($raw);
        $this->assertFileExists(public_path($raw));
        // cleanup — logo lands in the real public/logos dir
        @unlink(public_path($raw));
    }

    public function test_registration_records_referral(): void
    {
        $package = $this->makePackage();
        $referrer = User::factory()->create();
        $affiliate = SaAffiliate::create(['user_id' => $referrer->id, 'code' => 'REF42', 'commission_rate' => 10, 'is_active' => true]);

        $this->postJson('superadmin/api/register', [
            'company_name' => 'Referred Co',
            'first_name' => 'Ref',
            'last_name' => 'Owner',
            'email' => 'ref@co.test',
            'password' => 'Secret1234',
            'password_confirmation' => 'Secret1234',
            'package_id' => $package->id,
            'referral_code' => 'REF42',
        ])->assertCreated();

        $company = Company::where('name', 'Referred Co')->firstOrFail();
        $this->assertDatabaseHas('sa_referrals', [
            'affiliate_id' => $affiliate->id,
            'company_id' => $company->id,
        ]);
    }

    // ─── Impersonation ──────────────────────────────────────────────

    public function test_impersonation_roundtrip(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeTenantAdmin($company);
        SaCompanyMeta::create(['company_id' => $company->id, 'owner_user_id' => $owner->id]);
        $superadmin = $this->makeSuperadmin();

        $this->actingAs($superadmin)
            ->postJson("superadmin/api/businesses/{$company->id}/impersonate")
            ->assertOk();

        $this->assertSame($owner->id, Auth::id());
        $this->assertSame($superadmin->id, Session::get('impersonator_id'));

        // The start audit must name the PLATFORM actor, not the tenant
        // user — and carry impersonated_by like every tagged row.
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'superadmin',
            'action' => 'impersonation_started',
            'company_id' => $company->id,
            'user_id' => $superadmin->id,
            'impersonated_by' => $superadmin->id,
        ]);

        // Rows written inside the impersonated session carry the real
        // actor in impersonated_by automatically (AuditLog::creating).
        \Illuminate\Support\Facades\Session::put('impersonator_id', $superadmin->id);
        $midRow = \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $owner->id,
            'module' => 'test',
            'action' => 'mid_session_action',
        ]);
        $this->assertSame($superadmin->id, $midRow->impersonated_by);
        \Illuminate\Support\Facades\Session::forget('impersonator_id');

        // Ordinary rows stay untagged.
        $plainRow = \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $owner->id,
            'module' => 'test',
            'action' => 'normal_action',
        ]);
        $this->assertNull($plainRow->impersonated_by);

        // /api/user exposes the impersonation flag for the banner
        $this->actingAs($owner)
            ->withSession(['impersonator_id' => $superadmin->id])
            ->getJson('api/user')
            ->assertJsonPath('user.impersonated_by', $superadmin->id);

        $this->withSession(['impersonator_id' => $superadmin->id])
            ->postJson('superadmin/api/impersonation/leave')
            ->assertOk();

        $this->assertSame($superadmin->id, Auth::id());
        $this->assertNull(Session::get('impersonator_id'));

        // The end row keeps the admin tag even though the session key
        // was pulled before it was written.
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'superadmin',
            'action' => 'impersonation_ended',
            'user_id' => $superadmin->id,
            'impersonated_by' => $superadmin->id,
        ]);
    }

    // ─── Coupons ────────────────────────────────────────────────────

    public function test_coupon_applies_discount_at_checkout(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage(['price' => 100]);
        SaCoupon::create(['code' => 'SAVE25', 'discount_type' => 'percent', 'amount' => 25, 'is_active' => true]);

        $response = $this->actingAs($admin)
            ->postJson('superadmin/api/coupons/apply', ['code' => 'SAVE25', 'package_id' => $package->id])
            ->assertOk();
        $this->assertEquals(25.0, $response->json('data.discount'));
        $this->assertEquals(75.0, $response->json('data.total'));

        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'SAVE25'])
            ->assertCreated();

        $this->assertDatabaseHas('sa_subscriptions', [
            'company_id' => $company->id, 'price_paid' => 75, 'discount_amount' => 25,
        ]);
    }

    // ─── Suspension actions ─────────────────────────────────────────

    public function test_superadmin_can_suspend_and_activate_business(): void
    {
        $company = $this->makeCompany();
        $superadmin = $this->makeSuperadmin();

        $this->actingAs($superadmin)
            ->postJson("superadmin/api/businesses/{$company->id}/suspend")
            ->assertOk();
        $this->assertFalse((bool) $company->fresh()->is_active);

        $this->actingAs($superadmin)
            ->postJson("superadmin/api/businesses/{$company->id}/activate")
            ->assertOk();
        $this->assertTrue((bool) $company->fresh()->is_active);
    }

    // ─── Company create/delete is platform-level ────────────────────

    public function test_tenant_admin_cannot_create_company(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);

        $this->actingAs($admin)
            ->postJson('api/companies', ['name' => 'Sneaky Tenant'])
            ->assertStatus(403);

        $this->assertDatabaseMissing('companies', ['name' => 'Sneaky Tenant']);
    }

    public function test_superadmin_can_create_company(): void
    {
        $superadmin = $this->makeSuperadmin();

        $this->actingAs($superadmin)
            ->postJson('api/companies', ['name' => 'New Tenant', 'default_currency_code' => 'USD'])
            ->assertStatus(201);

        $this->assertDatabaseHas('companies', ['name' => 'New Tenant']);
    }

    public function test_tenant_admin_cannot_delete_any_company(): void
    {
        $company = $this->makeCompany();
        $other = $this->makeCompany('Other Co');
        $admin = $this->makeTenantAdmin($company);

        // Even their own company — deletion is platform-level in SaaS mode.
        $this->actingAs($admin)
            ->deleteJson("api/companies/{$company->id}")
            ->assertStatus(403);

        $this->actingAs($admin)
            ->deleteJson("api/companies/{$other->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('companies', ['id' => $company->id, 'id' => $other->id]);
    }

    public function test_tenant_admin_can_update_own_company_but_not_foreign(): void
    {
        $company = $this->makeCompany('Mine');
        $other = $this->makeCompany('Theirs');
        $admin = $this->makeTenantAdmin($company);

        $this->actingAs($admin)
            ->putJson("api/companies/{$other->id}", ['name' => 'Hijacked'])
            ->assertStatus(403);
        $this->assertSame('Theirs', $other->fresh()->name);

        $this->actingAs($admin)
            ->putJson("api/companies/{$company->id}", ['name' => 'Mine Renamed'])
            ->assertOk();
        $this->assertSame('Mine Renamed', $company->fresh()->name);
    }

    // ─── Expiry command ─────────────────────────────────────────────

    public function test_check_subscriptions_expires_overdue(): void
    {
        $company = $this->makeCompany();
        $package = $this->makePackage(['grace_days' => 0]);
        $sub = $this->subscribe($company, $package, ['ends_at' => now()->subDay()]);

        $this->artisan('superadmin:check-subscriptions')->assertSuccessful();
        $this->assertSame('expired', $sub->fresh()->status);
    }

    // ─── Offline payment lifecycle ──────────────────────────────────

    public function test_checkout_blocked_when_offline_payments_disabled(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage();
        SaSetting::set('enable_offline_payment', '0');

        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Offline payments are currently disabled.');

        $this->assertDatabaseMissing('sa_subscriptions', ['company_id' => $company->id]);
    }

    public function test_checkout_stores_payer_note_and_dispatches_superadmin_alert(): void
    {
        Queue::fake();
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $this->makeSuperadmin(); // alert recipient
        $package = $this->makePackage();

        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', [
                'package_id' => $package->id,
                'reference' => 'TXN-42',
                'note' => 'Paid via mobile money',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('sa_payments', [
            'company_id' => $company->id,
            'reference' => 'TXN-42',
            'payer_note' => 'Paid via mobile money',
        ]);
        Queue::assertPushed(SendEmail::class, fn ($job) => str_contains($job->subject, 'Offline payment received'));
    }

    public function test_subscription_show_returns_payment_settings(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        SaSetting::set('offline_payment_details', '<p>Bank: XYZ</p>');

        $this->actingAs($admin)
            ->getJson('superadmin/api/my/subscription')
            ->assertOk()
            ->assertJsonPath('data.payment_settings.offline_enabled', true)
            ->assertJsonPath('data.payment_settings.offline_instructions', '<p>Bank: XYZ</p>')
            ->assertJsonPath('data.billing_currency', 'USD');
    }

    public function test_billing_currency_is_configurable_and_exposed(): void
    {
        $superadmin = $this->makeSuperadmin();
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);

        // Superadmin sets the platform billing currency
        $this->actingAs($superadmin)
            ->putJson('superadmin/api/settings', [
                'enable_offline_payment' => true,
                'billing_currency' => 'kes',
            ])->assertOk();

        $this->assertSame('KES', SaSetting::billingCurrency());

        // Tenant's subscription payload reports it
        $this->actingAs($admin)
            ->getJson('superadmin/api/my/subscription')
            ->assertOk()
            ->assertJsonPath('data.billing_currency', 'KES');

        // Public registration options report it
        $this->getJson('superadmin/api/register/options')
            ->assertOk()
            ->assertJsonPath('billing_currency', 'KES');
    }

    public function test_proof_upload_stores_on_private_disk_and_is_authorized(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany();
        $other = $this->makeCompany('Other');
        $admin = $this->makeTenantAdmin($company);
        $superadmin = $this->makeSuperadmin();
        $package = $this->makePackage();

        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id])
            ->assertCreated();
        $payment = SaPayment::firstOrFail();

        $this->actingAs($admin)
            ->post("superadmin/api/my/payments/{$payment->id}/proof", [
                'proof' => \Illuminate\Http\UploadedFile::fake()->image('receipt.png'),
            ])
            ->assertOk();

        $this->assertNotNull($payment->fresh()->proof_path);
        Storage::disk('local')->assertExists($payment->fresh()->proof_path);

        // Owning tenant and superadmin can stream it; a foreign tenant cannot.
        Session::put('current_company_id', $company->id);
        $this->actingAs($admin)->get("superadmin/api/my/payments/{$payment->id}/proof")->assertOk();
        $this->actingAs($superadmin)->get("superadmin/api/payments/{$payment->id}/proof")->assertOk();

        $otherAdmin = User::factory()->create(['role' => 'admin']);
        $otherAdmin->companies()->attach($other);
        $this->actingAs($otherAdmin)
            ->withSession(['current_company_id' => $other->id])
            ->get("superadmin/api/my/payments/{$payment->id}/proof")
            ->assertNotFound();
    }

    public function test_approve_dispatches_owner_email_and_reject_requires_reason(): void
    {
        Queue::fake();
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        SaCompanyMeta::create(['company_id' => $company->id, 'owner_user_id' => $admin->id]);
        $superadmin = $this->makeSuperadmin();
        $package = $this->makePackage();

        $this->actingAs($admin)->postJson('superadmin/api/my/checkout', ['package_id' => $package->id]);
        $payment = SaPayment::firstOrFail();

        // Decline without a reason → validation error
        $this->actingAs($superadmin)
            ->postJson("superadmin/api/payments/{$payment->id}/reject", [])
            ->assertStatus(422);

        $this->actingAs($superadmin)
            ->postJson("superadmin/api/payments/{$payment->id}/reject", ['note' => 'Receipt invalid'])
            ->assertOk();
        $this->assertSame('rejected', $payment->fresh()->status);
        Queue::assertPushed(SendEmail::class, fn ($job) => $job->subject === 'Payment declined'
            && $job->email === $admin->email
            && str_contains($job->body, 'Receipt invalid'));

        // Second review is refused
        $this->actingAs($superadmin)
            ->postJson("superadmin/api/payments/{$payment->id}/approve")
            ->assertStatus(422);

        // Resubmission → new pending payment, approve → activation mail
        $this->actingAs($admin)->postJson('superadmin/api/my/checkout', ['package_id' => $package->id]);
        $payment2 = SaPayment::where('status', 'pending')->firstOrFail();
        $this->actingAs($superadmin)
            ->postJson("superadmin/api/payments/{$payment2->id}/approve")
            ->assertOk();
        Queue::assertPushed(SendEmail::class, fn ($job) => $job->subject === 'Subscription activated');
    }

    public function test_pending_payment_blocks_writes_with_pending_code(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage();

        $this->actingAs($admin)->postJson('superadmin/api/my/checkout', ['package_id' => $package->id]);

        $this->actingAs($admin)
            ->postJson('api/branches', ['name' => 'X'])
            ->assertStatus(402)
            ->assertJsonPath('code', 'subscription_pending');
    }

    public function test_payments_search_keeps_status_filter_scoped(): void
    {
        $superadmin = $this->makeSuperadmin();
        $pending = $this->makeCompany('PendingCo');
        $approved = $this->makeCompany('ApprovedCo');
        $package = $this->makePackage();

        $subA = SaSubscription::create(['company_id' => $pending->id, 'package_id' => $package->id, 'status' => 'pending']);
        $subB = SaSubscription::create(['company_id' => $approved->id, 'package_id' => $package->id, 'status' => 'active']);
        SaPayment::create(['subscription_id' => $subA->id, 'company_id' => $pending->id, 'amount' => 10, 'reference' => 'SHARED-REF', 'status' => 'pending']);
        SaPayment::create(['subscription_id' => $subB->id, 'company_id' => $approved->id, 'amount' => 10, 'reference' => 'SHARED-REF', 'status' => 'approved']);

        // Searching the pending queue by a shared reference must not leak
        // the approved payment.
        $res = $this->actingAs($superadmin)
            ->getJson('superadmin/api/payments?status=pending&search=SHARED-REF')
            ->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertSame('pending', $res->json('data.0.status'));
    }
}
