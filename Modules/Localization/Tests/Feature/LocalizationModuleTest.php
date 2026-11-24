<?php

namespace Modules\Localization\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaSubscription;
use Tests\TestCase;

class LocalizationModuleTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        return Company::create(['name' => 'Test Co', 'is_active' => true, 'default_currency_code' => 'USD']);
    }

    private function makeUser(Company $company, array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['role' => 'admin'], $attrs));
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return $user;
    }

    private function subscribe(Company $company, array $packageAttrs = []): void
    {
        $package = SaPackage::create(array_merge([
            'name' => 'Pkg '.uniqid(), 'price' => 50, 'interval' => 'month',
            'trial_days' => 0, 'grace_days' => 0, 'is_active' => true,
        ], $packageAttrs));

        SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $package->id,
            'status' => SaSubscription::STATUS_ACTIVE,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
    }

    // ─── Public reads ───────────────────────────────────────────────

    public function test_locales_endpoint_lists_languages_publicly(): void
    {
        $response = $this->getJson('lang/api/locales');

        $response->assertOk()
            ->assertJsonPath('default', 'en');

        $locales = collect($response->json('locales'))->keyBy('code');
        $this->assertSame('ltr', $locales['en']['dir']);
        $this->assertSame('rtl', $locales['ar']['dir']);
        $this->assertSame('العربية', $locales['ar']['native']);
    }

    public function test_dictionary_returns_strings_and_direction(): void
    {
        $response = $this->getJson('lang/api/dictionary/ar');

        $response->assertOk()
            ->assertJsonPath('locale', 'ar')
            ->assertJsonPath('dir', 'rtl');

        $strings = $response->json('strings');
        $this->assertIsArray($strings);
        $this->assertNotEmpty($strings);
        // English-as-key contract — keys are the source English text.
        $this->assertArrayHasKey('Cancel', $strings);
    }

    public function test_dictionary_rejects_unknown_locale(): void
    {
        $this->getJson('lang/api/dictionary/fr')->assertStatus(404);
    }

    // ─── Guest session locale ───────────────────────────────────────

    public function test_guest_locale_stores_session_only(): void
    {
        $this->postJson('lang/api/guest-locale', ['locale' => 'ar'])
            ->assertOk()
            ->assertJsonPath('locale', 'ar')
            ->assertJsonPath('dir', 'rtl');

        $this->assertSame('ar', session('ui_locale'));
    }

    public function test_guest_locale_rejects_unsupported_code(): void
    {
        $this->postJson('lang/api/guest-locale', ['locale' => 'zz'])
            ->assertStatus(422);
    }

    // ─── Authenticated preference ───────────────────────────────────

    public function test_locale_read_is_public_but_write_requires_auth(): void
    {
        // Guests resolve to session/default with a 200 — keeps the endpoint
        // off the session-recovery interceptor's 401 path — and learn from
        // `authenticated` which write endpoint applies.
        $this->getJson('lang/api/locale')
            ->assertOk()
            ->assertJsonPath('authenticated', false)
            ->assertJsonPath('locale', 'en');

        $this->postJson('lang/api/locale', ['locale' => 'ar'])->assertStatus(401);
    }

    public function test_locale_read_reflects_guest_session_choice(): void
    {
        $this->withSession(['ui_locale' => 'ar'])
            ->getJson('lang/api/locale')
            ->assertOk()
            ->assertJsonPath('locale', 'ar')
            ->assertJsonPath('dir', 'rtl')
            ->assertJsonPath('authenticated', false);
    }

    public function test_user_can_persist_own_locale(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeUser($company);

        $this->actingAs($user)
            ->postJson('lang/api/locale', ['locale' => 'ar'])
            ->assertOk()
            ->assertJsonPath('locale', 'ar')
            ->assertJsonPath('dir', 'rtl');

        $this->assertSame('ar', $user->fresh()->locale);
        $this->assertSame('ar', session('ui_locale'));
    }

    public function test_show_resolves_user_session_then_default(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeUser($company, ['locale' => 'ar']);

        $this->actingAs($user)
            ->getJson('lang/api/locale')
            ->assertOk()
            ->assertJsonPath('locale', 'ar')
            ->assertJsonPath('dir', 'rtl')
            ->assertJsonPath('authenticated', true);

        // No saved preference → configured default.
        $user2 = $this->makeUser($company);
        $user2->forceFill(['locale' => null])->save();
        $this->actingAs($user2)
            ->getJson('lang/api/locale')
            ->assertOk()
            ->assertJsonPath('locale', 'en');
    }

    public function test_update_rejects_unsupported_locale(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeUser($company);

        $this->actingAs($user)
            ->postJson('lang/api/locale', ['locale' => 'fr'])
            ->assertStatus(422);

        $this->assertNull($user->fresh()->locale);
    }

    // ─── SetUserLocale middleware — backend lines resolve ───────────

    public function test_validation_errors_render_in_user_language(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeUser($company, ['locale' => 'ar']);

        // POST an invalid locale — the 422's `in` message must come from
        // the module's ar/validation.php lines (SetUserLocale already ran).
        $response = $this->actingAs($user)
            ->postJson('lang/api/locale', ['locale' => 'zz']);

        $response->assertStatus(422);
        $message = $response->json('errors.locale.0') ?? '';
        $this->assertStringContainsString('غير صالحة', $message);
    }

    public function test_guest_session_locale_drives_validation_language(): void
    {
        // Guest picks Arabic on the login screen → subsequent validation
        // errors arrive in Arabic without any authenticated user.
        $response = $this->withSession(['ui_locale' => 'ar'])
            ->postJson('lang/api/guest-locale', ['locale' => 'zz']);

        $response->assertStatus(422);
        $this->assertStringContainsString('غير صالحة', $response->json('errors.locale.0') ?? '');
    }

    // ─── Per-company package gating ─────────────────────────────────

    public function test_package_excluding_module_gets_403(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeUser($company);
        $this->subscribe($company, ['enabled_modules' => ['Crm']]);

        $this->actingAs($user)
            ->getJson('lang/api/locales')
            ->assertStatus(403);
    }

    public function test_package_including_module_passes_gate(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeUser($company);
        $this->subscribe($company, ['enabled_modules' => ['Localization']]);

        $this->actingAs($user)
            ->getJson('lang/api/locales')
            ->assertOk();
    }
}
