<?php

namespace Modules\Superadmin\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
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
use Modules\Superadmin\Database\Seeders\SuperadminSeeder;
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

    /** Mint the single-use proof-of-inbox token verify-code would return. */
    private function mintVerifiedToken(string $email): string
    {
        $token = 'test-token-'.Str::random(8);
        Cache::put('reg-token:'.$token, strtolower($email), 3600);

        return $token;
    }

    /**
     * SA-05 — simulate a fresh auth.password_confirmed_at marker so
     * password.confirm-gated writes proceed. The array session driver
     * persists across requests within a test (same store
     * makeTenantAdmin's current_company_id rides).
     */
    private function confirmed(): static
    {
        Session::put('auth.password_confirmed_at', time());

        return $this;
    }

    /**
     * The (already-encrypted) session cookie value from a response —
     * feature tests don't carry response cookies forward, so OTP tests
     * must pass it via withUnencryptedCookie to stay in one session.
     */
    private function sessionCookieValue($response): string
    {
        return collect($response->headers->getCookies())
            ->first(fn ($c) => $c->getName() === config('session.cookie'))
            ->getValue();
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

        $this->actingAs($superadmin)->confirmed()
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

        $this->actingAs($superadmin)->confirmed()->postJson("superadmin/api/payments/{$payment->id}/approve");

        $commission = SaCommission::firstOrFail();
        $this->assertSame($affiliate->id, $commission->affiliate_id);
        $this->assertEquals(40.0, (float) $commission->amount);
    }

    public function test_commission_skipped_when_affiliate_owns_paying_tenant(): void
    {
        $company = $this->makeCompany();
        // The affiliate's account is a member of the PAYING company — a
        // circular commission. The referral row is seeded directly to
        // simulate a row written before the creation-time guard existed.
        $insider = $this->makeTenantAdmin($company);
        $superadmin = $this->makeSuperadmin();
        $affiliate = SaAffiliate::create([
            'user_id' => $insider->id, 'code' => 'SELF1', 'commission_rate' => 20, 'is_active' => true,
        ]);
        SaReferral::create(['affiliate_id' => $affiliate->id, 'company_id' => $company->id]);

        $package = $this->makePackage(['price' => 200]);
        $this->actingAs($insider)->postJson('superadmin/api/my/checkout', ['package_id' => $package->id]);
        $payment = SaPayment::firstOrFail();

        $this->actingAs($superadmin)->confirmed()->postJson("superadmin/api/payments/{$payment->id}/approve");

        // Payment approved — but no kickback to the affiliate's own pocket.
        $this->assertSame('approved', $payment->fresh()->status);
        $this->assertSame(0, SaCommission::count());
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

    public function test_expired_subscription_locks_all_access_until_payment(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage(['trial_days' => 14, 'grace_days' => 0]);
        $this->subscribe($company, $package, [
            'status' => SaSubscription::STATUS_TRIAL,
            'trial_ends_at' => now()->subDay(),
            'ends_at' => null,
        ]);

        // Full lockout — reads get the same 402 as writes now.
        $this->actingAs($admin)->getJson('api/products')
            ->assertStatus(402)
            ->assertJsonPath('code', 'subscription_expired');

        // Identity + billing endpoints stay reachable for the lock screen.
        $this->actingAs($admin)->getJson('api/user')->assertOk();
        $this->actingAs($admin)->getJson('api/company/current')
            ->assertOk()
            ->assertJsonPath('data.subscription.status', 'expired')
            ->assertJsonPath('data.subscription.package', $package->name);
        $this->actingAs($admin)->getJson('superadmin/api/my/subscription')->assertOk();

        // A browser page load still serves the shell (no JSON accept) so
        // the SPA can boot and render the lock screen.
        $this->actingAs($admin)->get('/')->assertOk();
    }

    public function test_pending_subscription_keeps_reads_open(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $this->subscribe($company, $this->makePackage(), [
            'status' => SaSubscription::STATUS_PENDING,
        ]);

        // Payment in review → read-only, NOT the full lockout.
        $this->actingAs($admin)->getJson('api/products')->assertOk();
    }

    public function test_live_trial_has_full_access(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $this->subscribe($company, $this->makePackage(['trial_days' => 14]), [
            'status' => SaSubscription::STATUS_TRIAL,
            'trial_ends_at' => now()->addDays(14),
            'ends_at' => null,
        ]);

        $this->actingAs($admin)->getJson('api/products')->assertOk();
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

    public function test_superadmin_can_assign_package_to_business(): void
    {
        $superadmin = $this->makeSuperadmin();
        $company = $this->makeCompany('Restricted Co');
        $package = $this->makePackage([
            'name' => 'No Accounting',
            'enabled_modules' => ['Crm'],
            'is_active' => false,
        ]);

        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/businesses/{$company->id}/assign-package", [
                'package_id' => $package->id,
            ])
            ->assertOk();

        $sub = SaSubscription::where('company_id', $company->id)->latest('id')->firstOrFail();
        $this->assertSame($package->id, $sub->package_id);
        $this->assertSame(SaSubscription::STATUS_ACTIVE, $sub->status);
        $this->assertTrue($sub->isLive());          // ends_at null — never write-locks
        $this->assertNull($sub->ends_at);

        // The new package's module allowlist applies immediately.
        $filtered = app(SubscriptionGate::class)->filterEnabled(['Accounting', 'Crm'], $company->id);
        $this->assertSame(['Crm'], $filtered);
    }

    public function test_tenant_admin_cannot_assign_package(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage();

        $this->actingAs($admin)
            ->postJson("superadmin/api/businesses/{$company->id}/assign-package", [
                'package_id' => $package->id,
            ])
            ->assertStatus(403);
    }

    public function test_gated_company_loses_accounting_api_access(): void
    {
        $company = $this->makeCompany('No-Accounting Co');
        $package = $this->makePackage(['enabled_modules' => ['Crm']]);
        $this->subscribe($company, $package);

        // Even a company admin — who bypasses permission checks — gets 403
        // because the module gate runs before the permission check.
        $admin = $this->makeTenantAdmin($company);
        $this->actingAs($admin)
            ->getJson('accounting/api/accounts')
            ->assertStatus(403)
            ->assertJsonPath('message', 'The Accounting module is not enabled for this company.');

        // A company WITHOUT the restriction keeps full access.
        $free = $this->makeCompany('Full Co');
        $this->subscribe($free, $this->makePackage(['enabled_modules' => null]));
        $freeAdmin = $this->makeTenantAdmin($free);
        $this->actingAs($freeAdmin)
            ->getJson('accounting/api/accounts')
            ->assertOk();
    }

    public function test_hrm_appears_in_module_lists(): void
    {
        // HRM is a core feature, not a plug-in — but the package checklist
        // (api/modules) and the enabled list must both advertise it.
        $superadmin = $this->makeSuperadmin();
        $this->actingAs($superadmin);

        $names = collect($this->getJson('api/modules')->json())->pluck('name');
        $this->assertContains('HRM', $names);

        $enabled = $this->getJson('api/modules/enabled')->assertOk()->json();
        $this->assertContains('HRM', $enabled);
    }

    public function test_gated_company_loses_hrm_api_access(): void
    {
        $company = $this->makeCompany('No-HRM Co');
        $package = $this->makePackage(['enabled_modules' => ['Crm']]);
        $this->subscribe($company, $package);

        // Even a company admin gets 403 — the module gate runs before
        // permission checks, exactly like the Accounting gate.
        $admin = $this->makeTenantAdmin($company);
        $this->actingAs($admin)
            ->getJson('api/employees')
            ->assertStatus(403)
            ->assertJsonPath('message', 'The HRM module is not enabled for this company.');

        // Employee self-service is gated too — but only its HRM paths.
        $this->actingAs($admin)
            ->getJson('api/self/payslips')
            ->assertStatus(403)
            ->assertJsonPath('code', 'module_disabled');

        // The enabled list the SPA consumes drops HRM as well.
        $enabled = $this->actingAs($admin)
            ->getJson('api/modules/enabled')
            ->assertOk()
            ->json();
        $this->assertNotContains('HRM', $enabled);
        $this->assertContains('Crm', $enabled);

        // A company whose package includes HRM keeps full access.
        $hrmCo = $this->makeCompany('HRM Co');
        $this->subscribe($hrmCo, $this->makePackage(['enabled_modules' => ['HRM']]));
        $hrmAdmin = $this->makeTenantAdmin($hrmCo);
        $this->actingAs($hrmAdmin)
            ->getJson('api/employees')
            ->assertOk();

        // Premium-style packages (null = all) include HRM automatically.
        $free = $this->makeCompany('Full Co');
        $this->subscribe($free, $this->makePackage(['enabled_modules' => null]));
        $freeAdmin = $this->makeTenantAdmin($free);
        $this->actingAs($freeAdmin)
            ->getJson('api/employees')
            ->assertOk();
    }

    // ─── Registration ───────────────────────────────────────────────

    public function test_public_registration_creates_tenant_owner_and_trial(): void
    {
        $package = $this->makePackage(['trial_days' => 14]);
        $email = 'owner@gmail.com';

        $this->postJson('superadmin/api/register', [
            'company_name' => 'New Biz',
            'first_name' => 'Owner',
            'last_name' => 'One',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken($email),
        ])->assertCreated();

        $company = Company::where('name', 'New Biz')->firstOrFail();
        $user = User::where('email', $email)->firstOrFail();

        $this->assertFalse((bool) $user->is_superadmin);
        $this->assertSame('Owner One', $user->name);
        $this->assertTrue($user->companies->contains($company));
        $this->assertSame($user->id, SaCompanyMeta::where('company_id', $company->id)->value('owner_user_id'));

        // Activation gate — no session, account pending until the link
        // is clicked.
        $this->assertGuest();
        $this->assertNull($user->email_verified_at);
        $this->assertTrue((bool) $user->email_verification_required);

        $sub = SaSubscription::where('company_id', $company->id)->firstOrFail();
        $this->assertSame('trial', $sub->status);
        $this->assertTrue($sub->isLive());
    }

    public function test_unverified_owner_cannot_log_in_until_verified(): void
    {
        $package = $this->makePackage();
        $email = 'gate@gmail.com';

        $this->postJson('superadmin/api/register', [
            'company_name' => 'Unverified Co',
            'first_name' => 'Gate',
            'last_name' => 'Keeper',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken($email),
        ])->assertCreated();

        // Registration now leaves the owner unverified (activation link
        // required) — no flip needed.
        $this->assertGuest();

        // Blocked at login — no session, explicit unverified code.
        $this->postJson('api/login', [
            'email' => $email,
            'password' => 'S3cret!4',
        ])->assertForbidden()->assertJsonPath('code', 'email_unverified');

        $this->assertGuest();

        // Once verified, the same credentials succeed.
        User::where('email', $email)->update([
            'email_verified_at' => now(),
            'email_verification_required' => false,
        ]);

        $this->postJson('api/login', [
            'email' => $email,
            'password' => 'S3cret!4',
        ])->assertOk();
    }

    public function test_activation_link_expires_after_ten_minutes(): void
    {
        $user = User::factory()->create(['email' => 'link@gmail.com']);
        $user->forceFill(['email_verification_required' => true, 'email_verified_at' => null])->save();

        $url = URL::temporarySignedRoute(
            'sa.verify-email',
            now()->addMinutes(10),
            ['user' => $user->id, 'hash' => sha1($user->email)]
        );

        // The GET hop alone must NOT activate — mail scanners prefetch
        // GETs. It redirects to the SPA carrying a signed POST URL.
        $location = $this->get($url)->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('activate_url=', $location);
        $this->assertNull($user->fresh()->email_verified_at);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $confirm = urldecode($params['activate_url']);
        $this->assertStringContainsString('verify-email/confirm', $confirm);

        // The POST hop is the real activation.
        $this->post($confirm)->assertOk();
        $fresh = $user->fresh();
        $this->assertNotNull($fresh->email_verified_at);
        $this->assertFalse((bool) $fresh->email_verification_required);

        // A link minted for a second account dies on BOTH hops once 10
        // minutes pass — the GET errors and the handed-out POST URL is
        // signed with the same expiry.
        $user2 = User::factory()->create(['email' => 'late@gmail.com']);
        $user2->forceFill(['email_verification_required' => true, 'email_verified_at' => null])->save();
        $stale = URL::temporarySignedRoute(
            'sa.verify-email',
            now()->addMinutes(10),
            ['user' => $user2->id, 'hash' => sha1($user2->email)]
        );
        $staleLocation = $this->get($stale)->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($staleLocation, PHP_URL_QUERY), $params2);

        $this->travel(11)->minutes();
        $this->get($stale)->assertRedirect('/?verify_error=1');
        $this->post(urldecode($params2['activate_url']))->assertForbidden();
        $this->assertNull($user2->fresh()->email_verified_at);
    }

    public function test_trial_clock_starts_at_activation(): void
    {
        Queue::fake();
        $package = $this->makePackage(['trial_days' => 14]);

        $email = 'slow@gmail.com';
        $this->postJson('superadmin/api/register', [
            'company_name' => 'Slow Co',
            'first_name' => 'Slow',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken($email),
        ])->assertCreated();

        $user = User::where('email', $email)->firstOrFail();
        $sub = SaSubscription::firstOrFail();
        $this->assertEqualsWithDelta(now()->addDays(14)->timestamp, \Illuminate\Support\Carbon::parse($sub->trial_ends_at)->timestamp, 5);

        // Activate 4 days in — the trial must rebase to activation+14d,
        // not keep the registration-time end date.
        $this->travel(4)->days();
        $url = URL::temporarySignedRoute(
            'sa.verify-email',
            now()->addMinutes(10),
            ['user' => $user->id, 'hash' => sha1($user->email)]
        );
        $location = $this->get($url)->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $this->post(urldecode($params['activate_url']))->assertOk();

        $sub->refresh();
        $this->assertSame(SaSubscription::STATUS_TRIAL, $sub->status);
        $this->assertEqualsWithDelta(now()->addDays(14)->timestamp, \Illuminate\Support\Carbon::parse($sub->trial_ends_at)->timestamp, 5);
        $this->assertEqualsWithDelta(now()->timestamp, \Illuminate\Support\Carbon::parse($sub->starts_at)->timestamp, 5);
    }

    // ─── Registration OTP (proof-of-inbox) ──────────────────────────

    public function test_register_requires_verification_token(): void
    {
        $package = $this->makePackage();

        // No token at all → validation 422.
        $this->postJson('superadmin/api/register', [
            'company_name' => 'No Token Co',
            'first_name' => 'No',
            'email' => 'nope@gmail.com',
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
        ])->assertUnprocessable();

        // Bogus token → 422 on email, nothing provisioned.
        $this->postJson('superadmin/api/register', [
            'company_name' => 'No Token Co',
            'first_name' => 'No',
            'email' => 'nope@gmail.com',
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => 'forged-token',
        ])->assertUnprocessable();

        // Token bound to a different address → 422.
        $this->postJson('superadmin/api/register', [
            'company_name' => 'No Token Co',
            'first_name' => 'No',
            'email' => 'nope@gmail.com',
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken('other@gmail.com'),
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('companies', ['name' => 'No Token Co']);
        $this->assertDatabaseMissing('users', ['email' => 'nope@gmail.com']);
    }

    public function test_register_requires_a_package_selection(): void
    {
        $package = $this->makePackage();
        $inactive = $this->makePackage(['is_active' => false]);
        $email = 'noplan@gmail.com';

        // No package at all → validation 422 naming package_id.
        $this->postJson('superadmin/api/register', [
            'company_name' => 'Planless Co',
            'first_name' => 'No',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'verification_token' => $this->mintVerifiedToken($email),
        ])->assertUnprocessable()->assertJsonValidationErrors('package_id');

        // An inactive package id is rejected the same way — a tenant
        // must land on a sellable plan.
        $this->postJson('superadmin/api/register', [
            'company_name' => 'Planless Co',
            'first_name' => 'No',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $inactive->id,
            'verification_token' => $this->mintVerifiedToken($email),
        ])->assertUnprocessable()->assertJsonValidationErrors('package_id');

        $this->assertDatabaseMissing('companies', ['name' => 'Planless Co']);
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertDatabaseMissing('sa_subscriptions', ['package_id' => $inactive->id]);
    }

    public function test_otp_flow_end_to_end(): void
    {
        Queue::fake();
        $package = $this->makePackage(['trial_days' => 7]);
        $email = 'signup@gmail.com';

        // 1) send-code queues a mail containing a 6-digit code. The OTP
        // is bound to the requesting session — carry the session cookie
        // forward like a browser would.
        $sendResponse = $this->postJson('superadmin/api/register/send-code', ['email' => $email])
            ->assertOk();
        $sessionCookie = $this->sessionCookieValue($sendResponse);

        $mail = null;
        Queue::assertPushed(SendEmail::class, function ($job) use (&$mail) {
            if (str_contains($job->subject, 'verification code')) {
                $mail = $job;
            }

            return true;
        });
        $this->assertNotNull($mail);
        $this->assertSame($email, $mail->email);
        $this->assertMatchesRegularExpression('/\b(\d{6})\b/', $mail->body);
        preg_match('/\b(\d{6})\b/', $mail->body, $m);
        $code = $m[1];

        // Wrong code → 422, no token. (withCredentials: postJson drops
        // cookies entirely without it — no browser simulation.)
        $this->withCredentials()
            ->withUnencryptedCookie(config('session.cookie'), $sessionCookie)
            ->postJson('superadmin/api/register/verify-code', [
                'email' => $email,
                'code' => $code === '000000' ? '000001' : '000000',
            ])->assertUnprocessable();

        // 2) Right code → single-use token.
        $token = $this->withUnencryptedCookie(config('session.cookie'), $sessionCookie)
            ->postJson('superadmin/api/register/verify-code', [
                'email' => $email,
                'code' => $code,
            ])->assertOk()->json('verification_token');
        $this->assertNotEmpty($token);

        // 3) Register with the token → provisioned, unverified, and an
        // activation email is queued (10-minute signed link).
        $this->postJson('superadmin/api/register', [
            'company_name' => 'OTP Co',
            'first_name' => 'Real',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $token,
        ])->assertCreated()->assertJsonPath('activation_required', true);

        $user = User::where('email', $email)->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $this->assertTrue((bool) $user->email_verification_required);
        $this->assertGuest();

        Queue::assertPushed(SendEmail::class, function ($job) use ($email) {
            return $job->email === $email && str_contains($job->subject, 'Activate your account');
        });

        // 4) Token was consumed — replay 422s.
        $this->postJson('superadmin/api/register', [
            'company_name' => 'Replay Co',
            'first_name' => 'Again',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'verification_token' => $token,
        ])->assertUnprocessable();
        $this->assertDatabaseMissing('companies', ['name' => 'Replay Co']);
    }

    public function test_send_code_rejects_fake_and_disposable_emails(): void
    {
        Queue::fake();

        // Unresolvable domain — the dns check fails the MX/A lookup.
        $this->postJson('superadmin/api/register/send-code', ['email' => 'user@nothing.invalid'])
            ->assertUnprocessable();

        // Disposable provider — real inbox, throwaway owner.
        $this->postJson('superadmin/api/register/send-code', ['email' => 'user@mailinator.com'])
            ->assertUnprocessable();

        // Same rules apply at register() itself (defense in depth).
        $this->postJson('superadmin/api/register', [
            'company_name' => 'Dispo Co',
            'first_name' => 'D',
            'email' => 'user@mailinator.com',
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'verification_token' => $this->mintVerifiedToken('user@mailinator.com'),
        ])->assertUnprocessable();

        Queue::assertNothingPushed();
    }

    public function test_send_code_is_non_enumerating_for_taken_email(): void
    {
        Queue::fake();
        User::factory()->create(['email' => 'taken@gmail.com']);

        // Identical 200 + the owner gets a sign-in notice, never a code.
        $this->postJson('superadmin/api/register/send-code', ['email' => 'taken@gmail.com'])
            ->assertOk();

        Queue::assertPushed(SendEmail::class, function ($job) {
            return $job->email === 'taken@gmail.com'
                && str_contains($job->body, 'already has an account');
        });
        // No OTP exists → verify-code can never mint a token for it.
        $this->postJson('superadmin/api/register/verify-code', [
            'email' => 'taken@gmail.com',
            'code' => '123456',
        ])->assertUnprocessable();
    }

    public function test_verify_code_burns_after_five_attempts(): void
    {
        Queue::fake();
        $email = 'attempts@gmail.com';

        $sendResponse = $this->postJson('superadmin/api/register/send-code', ['email' => $email])->assertOk();
        $sessionCookie = $this->sessionCookieValue($sendResponse);

        $mail = null;
        Queue::assertPushed(SendEmail::class, function ($job) use (&$mail) {
            $mail = $job;

            return true;
        });
        preg_match('/\b(\d{6})\b/', $mail->body, $m);
        $wrong = $m[1] === '123456' ? '654321' : '123456';

        // Same session — the only caller whose guesses touch the counter.
        for ($i = 0; $i < 5; $i++) {
            $this->withCredentials()
                ->withUnencryptedCookie(config('session.cookie'), $sessionCookie)
                ->postJson('superadmin/api/register/verify-code', [
                    'email' => $email, 'code' => $wrong,
                ])->assertUnprocessable();
        }

        // Code burned — even the RIGHT code now fails.
        $this->withUnencryptedCookie(config('session.cookie'), $sessionCookie)
            ->postJson('superadmin/api/register/verify-code', [
                'email' => $email, 'code' => $m[1],
            ])->assertUnprocessable();
    }

    public function test_foreign_session_cannot_burn_or_guess_the_otp(): void
    {
        Queue::fake();
        $email = 'victim@gmail.com';

        $response = $this->postJson('superadmin/api/register/send-code', ['email' => $email])->assertOk();
        $victimCookie = $this->sessionCookieValue($response);

        $mail = null;
        Queue::assertPushed(SendEmail::class, function ($job) use (&$mail) {
            $mail = $job;

            return true;
        });
        preg_match('/\b(\d{6})\b/', $mail->body, $m);

        // An attacker who knows only the email (a different session —
        // 'garbage' isn't a valid 40-char id → fresh id generated) gets
        // the same 422 as a wrong code, but the attempt counter is never
        // touched.
        for ($i = 0; $i < 5; $i++) {
            $this->withCredentials()
                ->withCookie(config('session.cookie'), 'garbage')
                ->postJson('superadmin/api/register/verify-code', [
                    'email' => $email, 'code' => '000000',
                ])->assertUnprocessable();
        }

        $otp = Cache::get('reg-otp:'.hash('sha256', $email));
        $this->assertNotNull($otp);
        $this->assertSame(0, $otp['attempts']);

        // …and the victim's own session still verifies normally — the
        // attacker's five guesses didn't even dent the counter.
        $this->withUnencryptedCookie(config('session.cookie'), $victimCookie)
            ->postJson('superadmin/api/register/verify-code', [
                'email' => $email, 'code' => $m[1],
            ])
            ->assertOk()
            ->assertJsonStructure(['verification_token']);
    }

    public function test_send_code_does_not_clobber_a_fresh_otp(): void
    {
        Queue::fake();
        $email = 'fresh@gmail.com';

        $this->postJson('superadmin/api/register/send-code', ['email' => $email])->assertOk();
        $first = Cache::get('reg-otp:'.hash('sha256', $email));

        // A stranger re-requesting for the same address can't rotate the
        // session binding or reset the code while it's fresh — identical
        // 200, no second email, payload untouched.
        $this->withCredentials()
            ->withCookie(config('session.cookie'), 'garbage')
            ->postJson('superadmin/api/register/send-code', ['email' => $email])
            ->assertOk();

        $this->assertSame($first, Cache::get('reg-otp:'.hash('sha256', $email)));
        Queue::assertPushed(SendEmail::class, 1);
    }

    public function test_public_resend_is_non_enumerating_and_rate_limited(): void
    {
        Queue::fake();

        // Unknown email — identical 200, nothing dispatched.
        $this->postJson('superadmin/api/email/resend', ['email' => 'nobody@nowhere.test'])
            ->assertOk();
        Queue::assertNothingPushed();

        // A real unverified owner gets a re-mailed link (no session needed).
        $user = User::factory()->create(['email' => 'pending@verify.test']);
        $user->forceFill(['email_verification_required' => true, 'email_verified_at' => null])->save();

        $this->postJson('superadmin/api/email/resend', ['email' => $user->email])
            ->assertOk();
        Queue::assertPushed(SendEmail::class, 1);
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
            'email' => 'jane@gmail.com',
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken('jane@gmail.com'),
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

        $user = User::where('email', 'jane@gmail.com')->firstOrFail();
        $this->assertSame('Dr Jane Smith', $user->name);
        $this->assertSame('janesmith', $user->username);

        // Wizard extras parked in registration_data
        $meta = SaCompanyMeta::where('company_id', $company->id)->firstOrFail();
        $this->assertSame('2024-01-15', $meta->registration_data['start_date']);
        $this->assertSame('fifo', $meta->registration_data['stock_accounting_method']);
        $this->assertSame('CST-456', $meta->registration_data['tax_number_2']);
        $this->assertSame(4, $meta->registration_data['fy_start_month']);

        // Welcome email queued for the owner
        Queue::assertPushed(SendEmail::class, fn ($job) => $job->email === 'jane@gmail.com');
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
        $package = $this->makePackage();

        // Taken username → non-enumerating fake 201; nothing provisioned.
        $this->postJson('superadmin/api/register', [
            'company_name' => 'Dup Co', 'first_name' => 'A',
            'username' => 'taken',
            'email' => 'dup@gmail.com',
            'password' => 'S3cret!4', 'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken('dup@gmail.com'),
        ])->assertCreated();
        $this->assertDatabaseMissing('companies', ['name' => 'Dup Co']);
        $this->assertDatabaseMissing('users', ['email' => 'dup@gmail.com']);

        $this->postJson('superadmin/api/register', [
            'company_name' => 'Dup Co', 'first_name' => 'A',
            'timezone' => 'Not/AZone',
            'email' => 'dup2@gmail.com',
            'password' => 'S3cret!4', 'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken('dup2@gmail.com'),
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
            'email' => 'logo@gmail.com',
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'logo' => $file,
            'verification_token' => $this->mintVerifiedToken('logo@gmail.com'),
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
            'email' => 'ref@gmail.com',
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'referral_code' => 'REF42',
            'verification_token' => $this->mintVerifiedToken('ref@gmail.com'),
        ])->assertCreated();

        $company = Company::where('name', 'Referred Co')->firstOrFail();
        $this->assertDatabaseHas('sa_referrals', [
            'affiliate_id' => $affiliate->id,
            'company_id' => $company->id,
        ]);
    }

    public function test_registration_ignores_self_referral(): void
    {
        Queue::fake();
        $package = $this->makePackage();
        $referrer = User::factory()->create(['email' => 'partner@gmail.com']);
        $affiliate = SaAffiliate::create(['user_id' => $referrer->id, 'code' => 'SELF42', 'commission_rate' => 10, 'is_active' => true]);

        // Affiliate registers their own second business while signed in —
        // different owner email, still circular. Company provisions (they
        // ARE a real customer) but no referral row means no kickback.
        $this->actingAs($referrer)->postJson('superadmin/api/register', [
            'company_name' => 'Self Referred Co',
            'first_name' => 'Self',
            'last_name' => 'Owner',
            'email' => 'second@gmail.com',
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'referral_code' => 'SELF42',
            'verification_token' => $this->mintVerifiedToken('second@gmail.com'),
        ])->assertCreated();

        $this->assertDatabaseHas('companies', ['name' => 'Self Referred Co']);
        $this->assertSame(0, SaReferral::where('affiliate_id', $affiliate->id)->count());
    }

    public function test_registration_writes_tenant_audit_row(): void
    {
        Queue::fake();
        $package = $this->makePackage();
        $email = 'audited@gmail.com';

        $this->postJson('superadmin/api/register', [
            'company_name' => 'Audited Co',
            'first_name' => 'Aud',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken($email),
        ])->assertCreated();

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'auth',
            'action' => 'tenant_registered',
            'subject_type' => 'Company',
            'subject_name' => 'Audited Co',
        ]);
    }

    public function test_purge_removes_abandoned_tenants_only(): void
    {
        Queue::fake();
        $package = $this->makePackage();

        // Abandoned self-registration — verified link never clicked.
        $ghost = 'ghost@gmail.com';
        $this->postJson('superadmin/api/register', [
            'company_name' => 'Ghost Co',
            'first_name' => 'Ghost',
            'email' => $ghost,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken($ghost),
        ])->assertCreated();
        $ghostCompany = Company::where('name', 'Ghost Co')->firstOrFail();

        // A healthy tenant with one verified member plus a stale
        // never-verified invitee — only the invitee should be purged.
        $healthy = $this->makeCompany('Healthy Co');
        $admin = $this->makeTenantAdmin($healthy);
        $invitee = User::factory()->create(['email' => 'stale-invite@x.com']);
        $invitee->forceFill([
            'email_verification_required' => true,
            'email_verified_at' => null,
            'created_at' => now()->subDays(30),
        ])->save();
        $invitee->companies()->attach($healthy);

        $this->travel(8)->days();

        // A brand-new abandoned registration — inside the 7-day window.
        $fresh = 'fresh@gmail.com';
        $this->postJson('superadmin/api/register', [
            'company_name' => 'Fresh Co',
            'first_name' => 'Fresh',
            'email' => $fresh,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken($fresh),
        ])->assertCreated();

        $this->artisan('superadmin:purge-unverified-tenants')->assertSuccessful();

        // The ghost tenant is gone whole — owner, company, sub, meta.
        $this->assertDatabaseMissing('users', ['email' => $ghost]);
        $this->assertDatabaseMissing('companies', ['id' => $ghostCompany->id]);
        $this->assertDatabaseMissing('sa_subscriptions', ['company_id' => $ghostCompany->id]);
        $this->assertDatabaseMissing('sa_company_meta', ['company_id' => $ghostCompany->id]);
        $this->assertDatabaseMissing('branches', ['company_id' => $ghostCompany->id]);

        // Within-window abandonment survives.
        $this->assertDatabaseHas('companies', ['name' => 'Fresh Co']);
        $this->assertDatabaseHas('users', ['email' => $fresh]);

        // Healthy tenant intact — only the stale invitee was removed.
        $this->assertDatabaseHas('companies', ['id' => $healthy->id]);
        $this->assertDatabaseHas('users', ['id' => $admin->id]);
        $this->assertDatabaseMissing('users', ['id' => $invitee->id]);
    }

    public function test_failed_trial_write_rolls_back_the_whole_tenant(): void
    {
        $package = $this->makePackage();
        $email = 'atomic@gmail.com';

        // startTrial blowing up post-commit used to leave a subscription-
        // less tenant behind — and a company with no plan is unrestricted
        // forever under module gating. The write now lives inside the
        // transaction, so the failure must erase everything.
        $this->mock(SubscriptionService::class, function ($mock) {
            $mock->shouldReceive('startTrial')
                ->andThrow(new \RuntimeException('subscription write failed'));
        });

        $this->postJson('superadmin/api/register', [
            'company_name' => 'Atomic Co',
            'first_name' => 'Atomic',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'referral_code' => 'DOESNOTEXIST',
            'verification_token' => $this->mintVerifiedToken($email),
        ])->assertServerError();

        $this->assertDatabaseMissing('companies', ['name' => 'Atomic Co']);
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertDatabaseMissing('branches', ['code' => 'HO', 'email' => $email]);
        $this->assertDatabaseMissing('sa_subscriptions', ['package_id' => $package->id]);
        $this->assertDatabaseMissing('sa_company_meta', ['owner_user_id' => User::where('email', $email)->value('id') ?? -1]);
        $this->assertGuest();
    }

    public function test_zero_trial_package_expires_instead_of_running_forever(): void
    {
        $package = $this->makePackage(['trial_days' => 0, 'grace_days' => 2]);
        $email = 'notrial@gmail.com';

        $this->postJson('superadmin/api/register', [
            'company_name' => 'No Trial Co',
            'first_name' => 'No',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken($email),
        ])->assertCreated();

        $company = Company::where('name', 'No Trial Co')->firstOrFail();
        $sub = SaSubscription::where('company_id', $company->id)->firstOrFail();
        $service = app(SubscriptionService::class);

        // 0-day trial is a concrete, already-past end — never a NULL
        // "permanent" grant.
        $this->assertSame('trial', $sub->status);
        $this->assertNotNull($sub->trial_ends_at);
        $this->assertFalse($sub->isLive());

        // The package's grace window still applies — pay up, then lock.
        $this->assertTrue($sub->inGrace());
        $this->assertSame('grace', $service->effectiveStatus($company->id));

        $this->travel(3)->days();
        $this->assertFalse($sub->inGrace());
        $this->assertSame('expired', $service->effectiveStatus($company->id));
        $this->assertFalse($service->writable($company->id));

        // Defense in depth — a hand-written trial row with NULL
        // trial_ends_at fails closed under isLive() too.
        $anomaly = SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $package->id,
            'status' => SaSubscription::STATUS_TRIAL,
            'starts_at' => now(),
            'trial_ends_at' => null,
        ]);
        $this->assertFalse($anomaly->isLive());
        $this->assertSame('expired', $service->effectiveStatus($company->id));
    }

    public function test_spoofed_forwarded_for_does_not_rotate_the_ip_bucket(): void
    {
        Queue::fake();

        // Default deploy trusts no proxies — a forged X-Forwarded-For must
        // NOT steer which per-IP bucket a request consumes (otherwise a
        // botnet-less attacker rotates buckets by lying about their IP).
        $this->postJson('superadmin/api/register/send-code',
            ['email' => 'xff@gmail.com'],
            ['X-Forwarded-For' => '203.0.113.9'])
            ->assertOk();

        $this->assertSame(0, RateLimiter::attempts('register-code-ip:203.0.113.9'));
        $this->assertSame(1, RateLimiter::attempts('register-code-ip:127.0.0.1'));
    }

    public function test_register_daily_cap_bounds_the_real_ip(): void
    {
        Queue::fake();
        $package = $this->makePackage();

        // Pre-fill 19 of the 20 daily slots for the real IP.
        for ($i = 0; $i < 19; $i++) {
            RateLimiter::hit('register-daily:127.0.0.1', 86400);
        }

        // Slot 20 — succeeds (the request itself is legitimate).
        $email = 'twenty@gmail.com';
        $this->postJson('superadmin/api/register', [
            'company_name' => 'Twenty Co',
            'first_name' => 'Twenty',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken($email),
        ])->assertCreated();

        // Slot 21 — refused even with a fresh verified email/token AND a
        // spoofed X-Forwarded-For: the bucket is the real IP's.
        $email2 = 'twentyone@gmail.com';
        $this->postJson('superadmin/api/register', [
            'company_name' => 'Twenty One Co',
            'first_name' => 'Next',
            'email' => $email2,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken($email2),
        ], ['X-Forwarded-For' => '198.51.100.7'])->assertStatus(429);

        $this->assertDatabaseMissing('companies', ['name' => 'Twenty One Co']);
    }

    public function test_registration_rejects_an_inactive_currency(): void
    {
        $package = $this->makePackage();
        Currency::create(['code' => 'ZZZ', 'name' => 'Dead Currency', 'symbol' => 'Z', 'is_active' => false]);

        $this->postJson('superadmin/api/register', [
            'company_name' => 'Dead Cur Co',
            'first_name' => 'Cur',
            'currency_code' => 'ZZZ',
            'email' => 'cur@gmail.com',
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $this->mintVerifiedToken('cur@gmail.com'),
        ])->assertJsonValidationErrors('currency_code');

        $this->assertDatabaseMissing('companies', ['name' => 'Dead Cur Co']);
    }

    public function test_register_429_does_not_consume_the_verification_token(): void
    {
        $package = $this->makePackage();
        $email = 'capped@gmail.com';
        $token = $this->mintVerifiedToken($email);

        // Cap already exhausted — the request 429s BEFORE the token pull,
        // so the proof-of-inbox survives for a later retry.
        for ($i = 0; $i < 20; $i++) {
            RateLimiter::hit('register-daily:127.0.0.1', 86400);
        }

        $this->postJson('superadmin/api/register', [
            'company_name' => 'Capped Co',
            'first_name' => 'Cap',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $token,
        ])->assertStatus(429);

        $this->assertSame($email, Cache::get('reg-token:'.$token));
    }

    public function test_duplicate_path_returns_same_trial_shape_and_keeps_token(): void
    {
        Queue::fake();
        $package = $this->makePackage();
        User::factory()->create(['email' => 'owner@gmail.com']);
        $token = $this->mintVerifiedToken('owner@gmail.com');

        // Duplicate answers carry the same payload shape as a real
        // provision — a missing/renamed key would fingerprint the oracle.
        $this->postJson('superadmin/api/register', [
            'company_name' => 'Dup Shape Co',
            'first_name' => 'Dup',
            'email' => 'owner@gmail.com',
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $token,
        ])->assertCreated()
            ->assertJsonPath('trial', $package->trial_days)
            ->assertJsonPath('activation_required', true);

        // The dup check runs before Cache::pull — the token is left to
        // expire naturally rather than consumed by a no-op request.
        $this->assertSame('owner@gmail.com', Cache::get('reg-token:'.$token));
    }

    public function test_send_code_daily_cap_and_clobber_noop_budget(): void
    {
        Queue::fake();
        $email = 'daily@gmail.com';

        // First send consumes one daily slot; an immediate resend hits the
        // <2-min anti-clobber early return — identical 200, no extra spend.
        $this->postJson('superadmin/api/register/send-code', ['email' => $email])->assertOk();
        $this->postJson('superadmin/api/register/send-code', ['email' => $email])->assertOk();
        $this->assertSame(1, RateLimiter::attempts('register-code-daily:'.$email));

        // Six sends/day per address is the absolute ceiling — a stranger
        // can't mail-bomb past it even from rotating IPs. (The still-fresh
        // OTP would early-return before the cap — drop it to test the arm.)
        for ($i = RateLimiter::attempts('register-code-daily:'.$email); $i < 6; $i++) {
            RateLimiter::hit('register-code-daily:'.$email, 86400);
        }
        RateLimiter::clear('register-code:'.$email); // isolate the daily arm
        Cache::forget('reg-otp:'.hash('sha256', $email));

        $this->postJson('superadmin/api/register/send-code', ['email' => $email])->assertStatus(429);
    }

    public function test_failed_provision_deletes_the_uploaded_logo(): void
    {
        $package = $this->makePackage();
        $dir = public_path('logos');
        $before = is_dir($dir) ? count(glob($dir.'/*')) : 0;

        $this->mock(SubscriptionService::class, function ($mock) {
            $mock->shouldReceive('startTrial')
                ->andThrow(new \RuntimeException('subscription write failed'));
        });

        $this->post('superadmin/api/register', [
            'company_name' => 'Logo Fail Co',
            'first_name' => 'Fail',
            'email' => 'logofail@gmail.com',
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'logo' => \Illuminate\Http\UploadedFile::fake()->image('logo.png', 100, 100),
            'verification_token' => $this->mintVerifiedToken('logofail@gmail.com'),
        ])->assertServerError();

        // The filesystem can't roll back with the transaction — the catch
        // removes the file so a failed tenant never orphans uploads.
        $after = is_dir($dir) ? count(glob($dir.'/*')) : 0;
        $this->assertSame($before, $after);
    }

    // ─── Impersonation ──────────────────────────────────────────────

    public function test_impersonation_roundtrip(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeTenantAdmin($company);
        SaCompanyMeta::create(['company_id' => $company->id, 'owner_user_id' => $owner->id]);
        $superadmin = $this->makeSuperadmin();

        $this->actingAs($superadmin)->confirmed()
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

        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/businesses/{$company->id}/suspend")
            ->assertOk();
        $this->assertFalse((bool) $company->fresh()->is_active);

        $this->actingAs($superadmin)->confirmed()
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

        Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);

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
        $this->actingAs($superadmin)->confirmed()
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
        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/payments/{$payment->id}/reject", [])
            ->assertStatus(422);

        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/payments/{$payment->id}/reject", ['note' => 'Receipt invalid'])
            ->assertOk();
        $this->assertSame('rejected', $payment->fresh()->status);
        Queue::assertPushed(SendEmail::class, fn ($job) => $job->subject === 'Payment declined'
            && $job->email === $admin->email
            && str_contains($job->body, 'Receipt invalid'));

        // Second review is refused
        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/payments/{$payment->id}/approve")
            ->assertStatus(422);

        // Resubmission → new pending payment, approve → activation mail
        $this->actingAs($admin)->postJson('superadmin/api/my/checkout', ['package_id' => $package->id]);
        $payment2 = SaPayment::where('status', 'pending')->firstOrFail();
        $this->actingAs($superadmin)->confirmed()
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

    // ─── Seeded tenant default subscription ──────────────────────────

    public function test_seeded_company_gets_an_active_starter_subscription(): void
    {
        $company = $this->makeCompany('SEHACORE LIMITED');
        SuperadminSeeder::seedPackages();

        SuperadminSeeder::seedDefaultSubscription();

        $sub = SaSubscription::where('company_id', $company->id)->sole();
        $this->assertSame('Starter', $sub->package->name);
        $this->assertSame(SaSubscription::STATUS_ACTIVE, $sub->status);
        $this->assertNull($sub->ends_at); // permanent — never write-locks
        $this->assertTrue($sub->isLive());

        // Idempotent — reseeding never duplicates.
        SuperadminSeeder::seedDefaultSubscription();
        $this->assertSame(1, SaSubscription::where('company_id', $company->id)->count());
    }

    public function test_seed_default_subscription_never_clobbers_an_existing_plan(): void
    {
        $company = $this->makeCompany('SEHACORE LIMITED');
        SuperadminSeeder::seedPackages();
        $premium = SaPackage::where('name', 'Premium')->firstOrFail();
        $this->subscribe($company, $premium);

        SuperadminSeeder::seedDefaultSubscription();

        $this->assertSame(1, SaSubscription::where('company_id', $company->id)->count());
        $this->assertSame('Premium', SaSubscription::where('company_id', $company->id)->sole()->package->name);
    }

    // ─── SA-02: a pending checkout never shadows the governing plan ──

    public function test_pending_checkout_does_not_lock_a_live_tenant(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage();
        $this->subscribe($company, $package);
        SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $package->id,
            'status' => SaSubscription::STATUS_PENDING,
        ]);

        $service = app(SubscriptionService::class);
        $this->assertSame('live', $service->effectiveStatus($company->id));
        $this->assertTrue($service->writable($company->id));

        // Writes keep flowing while the upgrade payment awaits review.
        $this->assertNotSame(402, $this->actingAs($admin)
            ->postJson('api/branches', ['name' => 'X'])->status());
    }

    public function test_rejected_checkout_restores_the_prior_plan(): void
    {
        $company = $this->makeCompany();
        $package = $this->makePackage();
        $this->subscribe($company, $package);
        $pending = SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $package->id,
            'status' => SaSubscription::STATUS_PENDING,
        ]);
        $payment = SaPayment::create([
            'subscription_id' => $pending->id,
            'company_id' => $company->id,
            'amount' => 10,
            'status' => SaPayment::STATUS_PENDING,
        ]);

        app(SubscriptionService::class)->rejectPayment($payment, $this->makeSuperadmin()->id, 'bad proof');

        // The failed attempt is cancelled and the live plan resurfaces.
        $this->assertSame(SaSubscription::STATUS_CANCELLED, $pending->fresh()->status);
        $service = app(SubscriptionService::class);
        $this->assertSame('live', $service->effectiveStatus($company->id));
        $this->assertTrue($service->writable($company->id));
    }

    public function test_rejected_checkout_on_the_only_subscription_stays_pending(): void
    {
        // Pending-only company (never had a plan): cancelling would leave
        // zero rows, which the service reads as an unrestricted legacy
        // install — the row stays pending so a re-checkout supersedes it.
        $company = $this->makeCompany();
        $pending = SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $this->makePackage()->id,
            'status' => SaSubscription::STATUS_PENDING,
        ]);
        $payment = SaPayment::create([
            'subscription_id' => $pending->id,
            'company_id' => $company->id,
            'amount' => 10,
            'status' => SaPayment::STATUS_PENDING,
        ]);

        app(SubscriptionService::class)->rejectPayment($payment, $this->makeSuperadmin()->id, 'bad proof');

        $this->assertSame(SaSubscription::STATUS_PENDING, $pending->fresh()->status);
        $this->assertSame('pending', app(SubscriptionService::class)->effectiveStatus($company->id));
    }

    public function test_expired_company_with_pending_checkout_stays_readonly(): void
    {
        $company = $this->makeCompany();
        $this->subscribe($company, $this->makePackage(), [
            'status' => SaSubscription::STATUS_EXPIRED,
            'ends_at' => now()->subDay(),
        ]);
        SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $this->makePackage()->id,
            'status' => SaSubscription::STATUS_PENDING,
        ]);

        $service = app(SubscriptionService::class);
        $this->assertSame('pending', $service->effectiveStatus($company->id));
        $this->assertFalse($service->writable($company->id));
    }

    // ─── SA-01: seeded platform-owner credential ─────────────────────

    public function test_seeded_superadmin_never_gets_the_default_password(): void
    {
        SuperadminSeeder::seedAccounts();

        $superadmin = User::where('email', 'superadmin@pay.com')->sole();
        $this->assertFalse(\Illuminate\Support\Facades\Hash::check('password', $superadmin->password));
        $this->assertTrue($superadmin->force_password_change);
    }

    public function test_reseed_flags_an_unrotated_default_credential(): void
    {
        User::factory()->create([
            'email' => 'superadmin@pay.com',
            'password' => 'password',
            'is_superadmin' => true,
        ]);

        SuperadminSeeder::seedAccounts();

        $superadmin = User::where('email', 'superadmin@pay.com')->sole();
        $this->assertTrue($superadmin->force_password_change);
    }

    public function test_flagged_user_is_api_locked_until_password_change(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $admin->forceFill(['force_password_change' => true, 'password' => 'Old!s99'])->save();

        $this->actingAs($admin)
            ->getJson('api/products')
            ->assertStatus(403)
            ->assertJsonPath('code', 'password_change_required');

        // The rotation endpoint stays reachable and lifts the gate.
        $this->actingAs($admin)
            ->postJson('api/auth/change-password', [
                'current_password' => 'Old!s99',
                'new_password' => 'N3w!S99',
                'new_password_confirmation' => 'N3w!S99',
            ])
            ->assertOk();

        $this->assertFalse((bool) $admin->fresh()->force_password_change);
    }

    // ─── SA-03 — atomic coupon redemption ───────────────────────────

    public function test_coupon_preview_never_consumes_a_use(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage(['price' => 100]);
        $coupon = SaCoupon::create([
            'code' => 'PREVIEW10', 'discount_type' => 'fixed', 'amount' => 10,
            'max_uses' => 1, 'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->postJson('superadmin/api/coupons/apply', ['code' => 'PREVIEW10', 'package_id' => $package->id])
            ->assertOk()
            ->assertJsonPath('data.total', 90);

        $this->assertSame(0, (int) $coupon->fresh()->used_count);
    }

    public function test_coupon_max_uses_enforced_atomically_at_checkout(): void
    {
        $companyA = $this->makeCompany('A Co');
        $companyB = $this->makeCompany('B Co');
        $adminA = $this->makeTenantAdmin($companyA);
        $adminB = $this->makeTenantAdmin($companyB);
        $package = $this->makePackage(['price' => 100]);
        SaCoupon::create([
            'code' => 'ONCE', 'discount_type' => 'fixed', 'amount' => 10,
            'max_uses' => 1, 'is_active' => true,
        ]);

        // First checkout takes the single use.
        Session::put('current_company_id', $companyA->id);
        $this->actingAs($adminA)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'ONCE'])
            ->assertCreated();

        // A second tenant racing the same code loses the conditional
        // increment — no over-redemption past max_uses.
        Session::put('current_company_id', $companyB->id);
        $this->actingAs($adminB)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'ONCE'])
            ->assertStatus(422);

        $coupon = SaCoupon::where('code', 'ONCE')->sole();
        $this->assertSame(1, (int) $coupon->used_count);
        $this->assertSame(0, SaSubscription::where('company_id', $companyB->id)->count());
    }

    public function test_rejected_payment_releases_coupon_use(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $superadmin = $this->makeSuperadmin();
        $package = $this->makePackage(['price' => 100]);
        $coupon = SaCoupon::create([
            'code' => 'RETRY', 'discount_type' => 'fixed', 'amount' => 10,
            'max_uses' => 1, 'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'RETRY'])
            ->assertCreated();
        $this->assertSame(1, (int) $coupon->fresh()->used_count);
        $payment = SaPayment::firstOrFail();

        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/payments/{$payment->id}/reject", ['note' => 'Invalid receipt']);
        $this->assertSame(0, (int) $coupon->fresh()->used_count);

        // The released use frees the code for the corrected retry.
        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'RETRY'])
            ->assertCreated();
        $this->assertSame(1, (int) $coupon->fresh()->used_count);
    }

    public function test_rejected_upgrade_releases_coupon_when_prior_plan_exists(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $superadmin = $this->makeSuperadmin();
        $package = $this->makePackage(['price' => 100]);
        $coupon = SaCoupon::create([
            'code' => 'UPG', 'discount_type' => 'fixed', 'amount' => 10,
            'max_uses' => 1, 'is_active' => true,
        ]);
        $this->subscribe($company, $package); // live prior plan

        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'UPG'])
            ->assertCreated();
        $payment = SaPayment::firstOrFail();

        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/payments/{$payment->id}/reject", ['note' => 'Fake receipt']);
        $this->assertSame(0, (int) $coupon->fresh()->used_count);

        // Prior plan resurfaced (the cancelled attempt is the NEWEST row —
        // governing picks the surviving ACTIVE one), and holds no coupon.
        $service = app(SubscriptionService::class);
        $this->assertSame(SaSubscription::STATUS_ACTIVE,
            $service->governingFor($company->id)?->status);
        $this->assertSame(1, SaSubscription::where('company_id', $company->id)
            ->where('status', SaSubscription::STATUS_CANCELLED)->count());
    }

    public function test_superseded_checkout_releases_coupon_for_retry(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage(['price' => 100]);
        $coupon = SaCoupon::create([
            'code' => 'AGAIN', 'discount_type' => 'fixed', 'amount' => 10,
            'max_uses' => 1, 'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'AGAIN'])
            ->assertCreated();

        // Same coupon on the re-checkout — the superseded attempt's use
        // is released inside the transaction, so the retry can re-take it.
        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'AGAIN'])
            ->assertCreated();

        $this->assertSame(1, (int) $coupon->fresh()->used_count);
        $this->assertSame(1, SaSubscription::where('company_id', $company->id)
            ->where('status', SaSubscription::STATUS_PENDING)->count());
        $this->assertSame(1, SaSubscription::where('company_id', $company->id)
            ->where('status', SaSubscription::STATUS_CANCELLED)->count());
    }

    // ─── SA-04 — audit coverage ─────────────────────────────────────

    public function test_payment_review_writes_audit_rows(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $superadmin = $this->makeSuperadmin();
        $package = $this->makePackage();

        $this->actingAs($admin)->postJson('superadmin/api/my/checkout', ['package_id' => $package->id]);
        $payment = SaPayment::firstOrFail();

        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/payments/{$payment->id}/approve");

        $row = \App\Models\HRMbot\AuditLog::where('module', 'superadmin')
            ->where('action', 'payment_approved')->sole();
        $this->assertSame($superadmin->id, $row->user_id);
        $this->assertSame($company->id, $row->company_id);
        $this->assertSame('SaPayment', $row->subject_type);
        $this->assertSame($payment->id, $row->subject_id);
        $this->assertSame('approved', $row->new_values['status'] ?? null);
    }

    public function test_package_coupon_affiliate_commission_writes_are_audited(): void
    {
        $superadmin = $this->makeSuperadmin();

        $this->actingAs($superadmin)->confirmed()
            ->postJson('superadmin/api/packages', [
                'name' => 'Audit Pkg', 'price' => 10, 'interval' => 'month',
                'trial_days' => 7, 'grace_days' => 0, 'is_active' => true,
            ])->assertCreated();
        $this->assertDatabaseHas('audit_logs', ['module' => 'superadmin', 'action' => 'package_created']);

        $this->actingAs($superadmin)->confirmed()
            ->postJson('superadmin/api/coupons', [
                'code' => 'AUD10', 'discount_type' => 'percent', 'amount' => 10, 'is_active' => true,
            ])->assertCreated();
        $this->assertDatabaseHas('audit_logs', ['module' => 'superadmin', 'action' => 'coupon_created']);

        $affiliateUser = User::factory()->create();
        $this->actingAs($superadmin)->confirmed()
            ->postJson('superadmin/api/affiliates', [
                'user_id' => $affiliateUser->id, 'commission_rate' => 15, 'is_active' => true,
            ])->assertCreated();
        $this->assertDatabaseHas('audit_logs', ['module' => 'superadmin', 'action' => 'affiliate_created']);

        $subscription = $this->subscribe($this->makeCompany(), $this->makePackage());
        $payment = SaPayment::create([
            'subscription_id' => $subscription->id, 'company_id' => $subscription->company_id,
            'amount' => 50, 'method' => 'offline', 'status' => 'approved',
        ]);
        $commission = SaCommission::create([
            'affiliate_id' => SaAffiliate::sole()->id, 'payment_id' => $payment->id,
            'amount' => 25, 'status' => 'pending',
        ]);
        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/commissions/{$commission->id}/pay")
            ->assertOk();
        $this->assertDatabaseHas('audit_logs', ['module' => 'superadmin', 'action' => 'commission_paid']);
    }

    public function test_commission_mark_paid_is_idempotent(): void
    {
        $superadmin = $this->makeSuperadmin();
        $affiliate = SaAffiliate::create([
            'user_id' => User::factory()->create()->id,
            'code' => 'PAYME', 'commission_rate' => 10, 'is_active' => true,
        ]);
        $subscription = $this->subscribe($this->makeCompany(), $this->makePackage());
        $payment = SaPayment::create([
            'subscription_id' => $subscription->id, 'company_id' => $subscription->company_id,
            'amount' => 50, 'method' => 'offline', 'status' => 'approved',
        ]);
        $commission = SaCommission::create([
            'affiliate_id' => $affiliate->id, 'payment_id' => $payment->id,
            'amount' => 25, 'status' => 'pending',
        ]);

        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/commissions/{$commission->id}/pay")
            ->assertOk();
        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/commissions/{$commission->id}/pay")
            ->assertStatus(422);
    }

    public function test_settings_update_and_broadcast_are_audited(): void
    {
        Queue::fake();
        $superadmin = $this->makeSuperadmin();
        $company = $this->makeCompany();
        $owner = User::factory()->create();
        SaCompanyMeta::create(['company_id' => $company->id, 'owner_user_id' => $owner->id]);
        $this->subscribe($company, $this->makePackage());

        $this->actingAs($superadmin)->confirmed()
            ->putJson('superadmin/api/settings', [
                'enable_offline_payment' => true,
                'support_email' => 'help@x.test',
            ])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['module' => 'superadmin', 'action' => 'settings_updated']);

        $this->actingAs($superadmin)->confirmed()
            ->postJson('superadmin/api/communicator/send', [
                'subject' => 'Maintenance window',
                'body' => 'Scheduled downtime tonight.',
            ])->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'superadmin',
            'action' => 'broadcast_sent',
            'subject_type' => 'Communicator',
        ]);
        Queue::assertPushed(SendEmail::class);
    }

    // ─── SA-05 — re-authentication gate ─────────────────────────────

    public function test_sensitive_action_requires_fresh_password_confirmation(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $superadmin = $this->makeSuperadmin();
        $package = $this->makePackage();

        $this->actingAs($admin)->postJson('superadmin/api/my/checkout', ['package_id' => $package->id]);
        $payment = SaPayment::firstOrFail();

        // No marker → 423, payment untouched.
        $this->actingAs($superadmin)
            ->postJson("superadmin/api/payments/{$payment->id}/approve")
            ->assertStatus(423);
        $this->assertSame('pending', $payment->fresh()->status);

        // Stale marker (older than AUTH_PASSWORD_TIMEOUT=300s) → 423.
        Session::put('auth.password_confirmed_at', time() - 400);
        $this->actingAs($superadmin)
            ->postJson("superadmin/api/payments/{$payment->id}/approve")
            ->assertStatus(423);

        // Fresh marker → proceeds.
        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/payments/{$payment->id}/approve")
            ->assertOk();
    }

    public function test_verify_password_establishes_the_confirmation_marker(): void
    {
        $superadmin = $this->makeSuperadmin();
        $superadmin->forceFill(['password' => 'Kn0w!99'])->save();

        // Wrong password → no marker, 422.
        $this->actingAs($superadmin)
            ->postJson('api/auth/verify-password', ['password' => 'wrong'])
            ->assertStatus(422);
        $this->assertNull(session('auth.password_confirmed_at'));

        // Correct password → marker set, gated action now proceeds.
        $this->actingAs($superadmin)
            ->postJson('api/auth/verify-password', ['password' => 'Kn0w!99'])
            ->assertOk();
        $this->assertNotNull(session('auth.password_confirmed_at'));

        $company = $this->makeCompany();
        $this->actingAs($superadmin)
            ->postJson("superadmin/api/businesses/{$company->id}/suspend")
            ->assertOk();
    }

    public function test_non_superadmin_cannot_reach_confirmed_routes(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);

        // superadmin middleware fires before password.confirm — the
        // boundary is 403 even with a fresh confirmation marker.
        $this->actingAs($admin)->confirmed()
            ->postJson("superadmin/api/businesses/{$company->id}/suspend")
            ->assertStatus(403);
        $this->assertTrue((bool) $company->fresh()->is_active);
    }

    // ─── SA-06 — CSP enforcement flag ───────────────────────────────

    public function test_csp_header_switches_with_enforce_flag(): void
    {
        config(['security.csp_enforce' => false]);
        $reportOnly = $this->get('/');
        $reportOnly->assertHeader('Content-Security-Policy-Report-Only');
        $this->assertFalse($reportOnly->headers->has('Content-Security-Policy')
            && ! $reportOnly->headers->has('Content-Security-Policy-Report-Only'));

        config(['security.csp_enforce' => true]);
        $enforced = $this->get('/');
        $enforced->assertHeader('Content-Security-Policy');
        $this->assertStringContainsString("object-src 'none'",
            $enforced->headers->get('Content-Security-Policy'));
    }

    // ─── SA-07 — state guards ───────────────────────────────────────

    public function test_redeemed_coupon_cannot_be_deleted(): void
    {
        $superadmin = $this->makeSuperadmin();
        $coupon = SaCoupon::create([
            'code' => 'USED1', 'discount_type' => 'fixed', 'amount' => 5,
            'used_count' => 1, 'is_active' => true,
        ]);

        $this->actingAs($superadmin)->confirmed()
            ->deleteJson("superadmin/api/coupons/{$coupon->id}")
            ->assertStatus(422);
        $this->assertDatabaseHas('sa_coupons', ['code' => 'USED1']);
    }

    public function test_suspend_activate_are_state_guarded(): void
    {
        $company = $this->makeCompany();
        $superadmin = $this->makeSuperadmin();

        // Already-active company can't be "activated" again.
        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/businesses/{$company->id}/activate")
            ->assertStatus(422);

        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/businesses/{$company->id}/suspend")
            ->assertOk();

        // Second suspend is refused — and wrote no second audit row.
        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/businesses/{$company->id}/suspend")
            ->assertStatus(422);
        $this->assertSame(1, \App\Models\HRMbot\AuditLog::where('action', 'business_suspended')->count());
    }

    public function test_assign_package_refused_while_payment_review_pending(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $superadmin = $this->makeSuperadmin();
        $package = $this->makePackage();

        $this->actingAs($admin)->postJson('superadmin/api/my/checkout', ['package_id' => $package->id]);

        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/businesses/{$company->id}/assign-package", [
                'package_id' => $package->id,
            ])->assertStatus(422);
    }

    // ─── SA-08 — per-company coupon ledger ──────────────────────────

    public function test_company_cannot_redeem_same_coupon_twice(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $superadmin = $this->makeSuperadmin();
        $package = $this->makePackage(['price' => 100]);
        $coupon = SaCoupon::create([
            'code' => 'LOYAL', 'discount_type' => 'fixed', 'amount' => 10,
            'is_active' => true,
        ]);

        // First redemption → approve → ledger row is permanent.
        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'LOYAL'])
            ->assertCreated();
        $payment = SaPayment::firstOrFail();
        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/payments/{$payment->id}/approve")->assertOk();

        // Next billing cycle, same code → refused at preview AND checkout.
        $this->actingAs($admin)
            ->postJson('superadmin/api/coupons/apply', ['code' => 'LOYAL', 'package_id' => $package->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'You have already redeemed this coupon.');
        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'LOYAL'])
            ->assertStatus(422);
        $this->assertSame(1, (int) $coupon->fresh()->used_count);
        $this->assertSame(1, \Modules\Superadmin\Models\SaCouponRedemption::count());
    }

    public function test_released_redemption_frees_company_for_retry(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $superadmin = $this->makeSuperadmin();
        $package = $this->makePackage(['price' => 100]);
        SaCoupon::create([
            'code' => 'LEDGER', 'discount_type' => 'fixed', 'amount' => 10,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'LEDGER'])
            ->assertCreated();
        $this->assertDatabaseHas('sa_coupon_redemptions', ['company_id' => $company->id]);

        // Reject → ledger row AND use released → retry redeems cleanly.
        $payment = SaPayment::firstOrFail();
        $this->actingAs($superadmin)->confirmed()
            ->postJson("superadmin/api/payments/{$payment->id}/reject", ['note' => 'Bad proof']);
        $this->assertDatabaseMissing('sa_coupon_redemptions', ['company_id' => $company->id]);

        $this->actingAs($admin)
            ->postJson('superadmin/api/my/checkout', ['package_id' => $package->id, 'coupon' => 'LEDGER'])
            ->assertCreated();
        $this->assertDatabaseHas('sa_coupon_redemptions', ['company_id' => $company->id]);
    }

    // ─── SA-09 — communicator dispatch bound ────────────────────────

    public function test_communicator_send_is_rate_limited(): void
    {
        Queue::fake();
        $superadmin = $this->makeSuperadmin();
        $this->actingAs($superadmin)->confirmed();

        $last = null;
        for ($i = 0; $i < 11; $i++) {
            $last = $this->postJson('superadmin/api/communicator/send', [
                'subject' => "Blast {$i}", 'body' => 'body',
            ]);
        }

        $last->assertStatus(429);
    }

    // ─── SA-10 — bounded numeric/date inputs ───────────────────────

    public function test_package_rules_reject_unbounded_numerics(): void
    {
        $superadmin = $this->makeSuperadmin();
        $this->actingAs($superadmin)->confirmed();

        $this->postJson('superadmin/api/packages', [
            'name' => 'Overflow', 'price' => 99999999999, 'interval' => 'month',
            'product_limit' => 50000000,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['price', 'product_limit']);
    }

    public function test_coupon_rules_reject_unbounded_inputs(): void
    {
        $superadmin = $this->makeSuperadmin();
        $this->actingAs($superadmin)->confirmed();

        $this->postJson('superadmin/api/coupons', [
            'code' => 'BIG', 'discount_type' => 'fixed',
            'amount' => 99999999999, 'max_uses' => 5000000,
            'expires_at' => now()->subDay()->toDateString(),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['amount', 'max_uses', 'expires_at']);
    }

    public function test_assign_package_rejects_backdated_end(): void
    {
        $superadmin = $this->makeSuperadmin();
        $company = $this->makeCompany();
        $package = $this->makePackage();
        $this->actingAs($superadmin)->confirmed();

        $this->postJson("superadmin/api/businesses/{$company->id}/assign-package", [
            'package_id' => $package->id,
            'ends_at' => now()->subWeek()->toDateString(),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['ends_at']);
    }

    // ─── SA-11 — proof-file GC ─────────────────────────────────────

    public function test_proof_replacement_deletes_old_file(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage();
        $subscription = $this->subscribe($company, $package, [
            'status' => SaSubscription::STATUS_PENDING, 'ends_at' => null,
        ]);
        $payment = SaPayment::create([
            'subscription_id' => $subscription->id, 'company_id' => $company->id,
            'amount' => 10, 'status' => SaPayment::STATUS_PENDING,
        ]);

        $this->actingAs($admin)->post("superadmin/api/my/payments/{$payment->id}/proof", [
            'proof' => \Illuminate\Http\UploadedFile::fake()->image('first.png'),
        ])->assertOk();
        $first = $payment->fresh()->proof_path;
        Storage::disk('local')->assertExists($first);

        $this->actingAs($admin)->post("superadmin/api/my/payments/{$payment->id}/proof", [
            'proof' => \Illuminate\Http\UploadedFile::fake()->image('second.png'),
        ])->assertOk();

        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($payment->fresh()->proof_path);
        $this->assertNotSame($first, $payment->fresh()->proof_path);
    }

    public function test_purge_command_sweeps_expired_rejected_and_orphans_only(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany();
        $package = $this->makePackage();
        $subscription = $this->subscribe($company, $package);

        // Old rejected payment → purged + column cleared.
        Storage::disk('local')->put('sa_payment_proofs/old.png', 'x');
        $old = SaPayment::create([
            'subscription_id' => $subscription->id, 'company_id' => $company->id,
            'amount' => 10, 'status' => SaPayment::STATUS_REJECTED,
            'proof_path' => 'sa_payment_proofs/old.png',
        ]);
        SaPayment::where('id', $old->id)->update(['updated_at' => now()->subDays(100)]);

        // Recent rejected → still inside the retention window.
        Storage::disk('local')->put('sa_payment_proofs/recent.png', 'x');
        $recent = SaPayment::create([
            'subscription_id' => $subscription->id, 'company_id' => $company->id,
            'amount' => 10, 'status' => SaPayment::STATUS_REJECTED,
            'proof_path' => 'sa_payment_proofs/recent.png',
        ]);

        // Orphan — referenced by no row.
        Storage::disk('local')->put('sa_payment_proofs/orphan.png', 'x');

        // Approved — audit trail, retained forever.
        Storage::disk('local')->put('sa_payment_proofs/approved.png', 'x');
        SaPayment::create([
            'subscription_id' => $subscription->id, 'company_id' => $company->id,
            'amount' => 10, 'status' => SaPayment::STATUS_APPROVED,
            'proof_path' => 'sa_payment_proofs/approved.png',
        ]);

        $this->artisan('superadmin:purge-payment-proofs')->assertSuccessful();

        Storage::disk('local')->assertMissing('sa_payment_proofs/old.png');
        $this->assertNull($old->fresh()->proof_path);
        Storage::disk('local')->assertExists('sa_payment_proofs/recent.png');
        $this->assertSame('sa_payment_proofs/recent.png', $recent->fresh()->proof_path);
        Storage::disk('local')->assertMissing('sa_payment_proofs/orphan.png');
        Storage::disk('local')->assertExists('sa_payment_proofs/approved.png');
    }

    // ─── SA-12 — centralized limit enforcement ─────────────────────

    public function test_limit_headroom_counts_slots_and_uncaps_without_subscription(): void
    {
        $company = $this->makeCompany();
        $package = $this->makePackage(['invoice_limit' => 2]);
        $this->subscribe($company, $package);
        $gate = app('superadmin.gating');

        $this->assertSame(2, $gate->limitHeadroom($company->id, 'invoice'));

        \Illuminate\Support\Facades\DB::table('sales')->insert([
            ['company_id' => $company->id, 'invoice_no' => 'INV-1', 'sale_date' => now(), 'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $company->id, 'invoice_no' => 'INV-2', 'sale_date' => now(), 'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->assertSame(0, $gate->limitHeadroom($company->id, 'invoice'));

        // Draft sales don't consume invoice slots.
        \Illuminate\Support\Facades\DB::table('sales')->insert(
            ['company_id' => $company->id, 'invoice_no' => 'DR-1', 'sale_date' => now(), 'status' => 'DRAFT', 'created_at' => now(), 'updated_at' => now()]
        );
        $this->assertSame(0, $gate->limitHeadroom($company->id, 'invoice'));

        // No subscription → NULL (uncapped legacy).
        $this->assertNull($gate->limitHeadroom($this->makeCompany()->id, 'invoice'));
        // No limit on the package → NULL.
        $uncapped = $this->makeCompany();
        $this->subscribe($uncapped, $this->makePackage(['invoice_limit' => null]));
        $this->assertNull($gate->limitHeadroom($uncapped->id, 'invoice'));
    }

    public function test_convert_endpoints_hit_invoice_cap(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage(['invoice_limit' => 1]);
        $this->subscribe($company, $package);
        \Illuminate\Support\Facades\DB::table('sales')->insert(
            ['company_id' => $company->id, 'invoice_no' => 'INV-1', 'sale_date' => now(), 'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now()]
        );

        // A quotation-to-sale convert mints an invoice — the regex-mapped
        // limit route must 402 it even though the path isn't api/sales.
        $quotationId = \Illuminate\Support\Facades\DB::table('quotations')->insertGetId([
            'company_id' => $company->id,
            'quote_number' => 'Q-1', 'quote_date' => now(), 'valid_until' => now()->addWeek(),
            'status' => 'DRAFT', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $proformaId = \Illuminate\Support\Facades\DB::table('proformas')->insertGetId([
            'company_id' => $company->id,
            'proforma_number' => 'P-1', 'proforma_date' => now(), 'valid_until' => now()->addWeek(),
            'status' => 'DRAFT', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($admin)->postJson("api/quotations/{$quotationId}/convert")
            ->assertStatus(402)->assertJsonPath('code', 'package_limit_reached');
        $this->actingAs($admin)->postJson("api/proformas/{$proformaId}/convert")
            ->assertStatus(402)->assertJsonPath('code', 'package_limit_reached');
    }

    public function test_offline_sync_sale_items_respect_invoice_cap(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage(['invoice_limit' => 1]);
        $this->subscribe($company, $package);

        // Cap already reached → the replayed sale must fail per-item,
        // not mint invoice #2.
        \Illuminate\Support\Facades\DB::table('sales')->insert(
            ['company_id' => $company->id, 'invoice_no' => 'INV-1', 'sale_date' => now(), 'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now()]
        );

        $res = $this->actingAs($admin)->postJson('/api/offline/sync', [
            'items' => [[
                'type' => 'sale',
                'client_request_id' => 'cap-test-1',
                'payload' => ['items' => []],
            ]],
        ]);

        $res->assertOk()
            ->assertJsonPath('data.failed', 1)
            ->assertJsonPath('data.results.0.status', 'FAILED');
        $this->assertStringContainsString('invoice limit', $res->json('data.results.0.error'));
    }

    public function test_product_import_rejects_batch_over_headroom(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeTenantAdmin($company);
        $package = $this->makePackage(['product_limit' => 1]);
        $this->subscribe($company, $package);
        \App\Models\POSbot\Product::create([
            'company_id' => $company->id, 'name' => 'Existing',
            'sku' => 'EX-1', 'type' => 'physical', 'is_active' => true,
        ]);

        // At cap already — the middleware pre-check 402s before the file
        // is even parsed.
        $this->actingAs($admin)->post('api/products/import', [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('p.csv', 1, 'text/csv'),
        ])->assertStatus(402)->assertJsonPath('code', 'package_limit_reached');
    }

    public function test_impersonation_end_audit_never_fabricates_company(): void
    {
        $superadmin = $this->makeSuperadmin();
        $target = User::factory()->create(['role' => 'admin']);

        $this->actingAs($target);
        \Illuminate\Support\Facades\Session::put('impersonator_id', $superadmin->id);
        $this->postJson('superadmin/api/impersonation/leave')->assertOk();

        // No resolvable tenant → platform-level audit row, not company 1.
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'impersonation_ended',
            'company_id' => null,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'impersonation_ended',
            'company_id' => 1,
        ]);
    }
}
