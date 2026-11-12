<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * C2–C4 — currency catalog hardening: platform-reserved manage code,
 * immutable codes, in-use delete guard across loose string references,
 * and is_active enforcement on picker feeds.
 */
class CurrencyManagementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        Session::put('current_company_id', $this->company->id);
    }

    private function makeRole(string $code, array $permissionCodes = [], ?int $companyId = null): Role
    {
        $role = Role::create([
            'name' => ucfirst($code) . '-' . ($companyId ?? 'p'),
            'code' => $code,
            'status' => 'active',
            'company_id' => $companyId,
        ]);
        foreach ($permissionCodes as $permCode) {
            $perm = Permission::firstOrCreate(
                ['code' => $permCode],
                ['name' => $permCode, 'status' => 'active']
            );
            $role->permissions()->attach($perm->id);
        }

        return $role;
    }

    private function makeUser(array $attrs = [], ?Company $company = null): User
    {
        $super = $attrs['is_superadmin'] ?? null;
        unset($attrs['is_superadmin']);

        $user = User::factory()->create([
            'password' => bcrypt('S3cr!t12'),
            'status' => 'active',
            ...$attrs,
        ]);
        if ($super !== null) {
            $user->forceFill(['is_superadmin' => (bool) $super])->save();
        }
        $user->companies()->attach($company ?? $this->company);

        return $user;
    }

    private function currency(string $code = 'USD', array $attrs = []): Currency
    {
        return Currency::create([
            'code' => $code,
            'name' => $attrs['name'] ?? "Test {$code}",
            'symbol' => $attrs['symbol'] ?? '$',
            'is_active' => $attrs['is_active'] ?? true,
        ]);
    }

    // ---------------------------------------------------------------
    // C2 — currencies.manage is platform-reserved
    // ---------------------------------------------------------------

    public function test_tenant_role_holder_of_currencies_manage_is_denied(): void
    {
        // Even when a tenant role grants the code, permissionCodes()
        // filters platform-reserved entries for non-superadmins.
        $this->makeRole('cur-mgr', ['currencies.manage'], $this->company->id);
        $actor = $this->makeUser(['role' => 'cur-mgr']);
        $this->currency();

        $this->actingAs($actor)->getJson('/api/currencies')->assertForbidden();
        $this->actingAs($actor)->postJson('/api/currencies', [
            'code' => 'EUR', 'name' => 'Euro',
        ])->assertForbidden();
    }

    public function test_currencies_manage_cannot_be_assigned_to_a_role(): void
    {
        $this->makeRole('assigner', ['permissions.assign', 'roles.view'], $this->company->id);
        $actor = $this->makeUser(['role' => 'assigner']);
        $target = $this->makeRole('tenant-role', [], $this->company->id);
        $perm = Permission::firstOrCreate(['code' => 'currencies.manage'], ['name' => 'x', 'status' => 'active']);

        $res = $this->actingAs($actor)->postJson('/api/permissions/assign', [
            'role_id' => $target->id,
            'permission_ids' => [$perm->id],
        ])->assertForbidden();

        $this->assertStringContainsString('platform-reserved', $res->json('message'));
        $this->assertDatabaseMissing('permission_role', [
            'role_id' => $target->id, 'permission_id' => $perm->id,
        ]);
    }

    public function test_superadmin_manages_currencies(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $this->currency();

        $this->actingAs($super)->getJson('/api/currencies')->assertOk();
        $this->actingAs($super)->postJson('/api/currencies', [
            'code' => 'EUR', 'name' => 'Euro',
        ])->assertCreated();
    }

    public function test_tenant_admin_reads_but_cannot_write_currencies(): void
    {
        // Admins bypass the permission map (the page stays viewable), but
        // writes are the platform owner's alone — enforced server-side.
        $admin = $this->makeUser(['role' => 'admin']);
        $this->currency('ZZZ');
        $zzzId = Currency::where('code', 'ZZZ')->value('id');

        // GET reads are tenant-visible (currencies.view — admin bypass
        // covers the non-reserved code); writes stay superadmin-only.
        $this->actingAs($admin)->getJson('/api/currencies')->assertOk();

        $this->actingAs($admin)->postJson('/api/currencies', [
            'code' => 'EUR', 'name' => 'Euro',
        ])->assertForbidden();

        $this->actingAs($admin)->putJson("/api/currencies/{$zzzId}", [
            'name' => 'Renamed',
        ])->assertForbidden();

        $this->actingAs($admin)->deleteJson("/api/currencies/{$zzzId}")
            ->assertForbidden();

        $this->assertDatabaseMissing('currencies', ['code' => 'EUR']);
        $this->assertSame('Test ZZZ', Currency::findOrFail($zzzId)->name);
    }

    public function test_view_grant_reads_but_cannot_write_currencies(): void
    {
        // A non-admin role holding currencies.view sees the list; writes
        // still 403 — manage is platform-reserved AND the controller
        // enforces superadmin directly.
        $this->makeRole('cur-view', ['currencies.view'], $this->company->id);
        $viewer = $this->makeUser(['role' => 'cur-view']);
        $this->currency('ZZZ');
        $zzzId = Currency::where('code', 'ZZZ')->value('id');

        $this->actingAs($viewer)->getJson('/api/currencies')->assertOk();
        $this->actingAs($viewer)->postJson('/api/currencies', [
            'code' => 'EUR', 'name' => 'Euro',
        ])->assertForbidden();
        $this->actingAs($viewer)->deleteJson("/api/currencies/{$zzzId}")
            ->assertForbidden();
    }

    public function test_picker_search_stays_open_to_all_users(): void
    {
        // The {x}-wildcard view rule must not swallow the open picker
        // feed — same-depth method rules resolve last-in-map.
        $actor = $this->makeUser();
        $this->currency('USD');

        $this->actingAs($actor)->getJson('/api/currencies/search?search=US')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'USD');
    }

    // ---------------------------------------------------------------
    // C3 — immutable code + in-use delete guard
    // ---------------------------------------------------------------

    public function test_update_cannot_change_code(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $currency = $this->currency();

        $this->actingAs($super)->putJson("/api/currencies/{$currency->id}", [
            'code' => 'USX', 'name' => 'Renamed',
        ])->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->assertSame('USD', $currency->fresh()->code);
    }

    public function test_update_omitting_code_leaves_it_untouched(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $currency = $this->currency();

        $this->actingAs($super)->putJson("/api/currencies/{$currency->id}", [
            'name' => 'Renamed Dollar', 'is_active' => true,
        ])->assertOk();

        $fresh = $currency->fresh();
        $this->assertSame('USD', $fresh->code);
        $this->assertSame('Renamed Dollar', $fresh->name);
    }

    public function test_destroy_blocked_by_company_default_currency(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $currency = $this->currency(); // setUp company holds USD

        $res = $this->actingAs($super)->deleteJson("/api/currencies/{$currency->id}")
            ->assertUnprocessable();

        $this->assertStringContainsString('company default currencies', $res->json('message'));
        $this->assertDatabaseHas('currencies', ['code' => 'USD']);
    }

    public function test_destroy_blocked_by_payroll_reference(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $currency = $this->currency('ZZZ');
        DB::table('allowances')->insert([
            'name' => 'Transport', 'code' => 'TRN', 'type' => 'fixed',
            'amount' => 10, 'currency_code' => 'ZZZ',
            'calculation_base' => 'basic_salary', 'status' => 'active',
            'company_id' => $this->company->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $res = $this->actingAs($super)->deleteJson("/api/currencies/{$currency->id}")
            ->assertUnprocessable();

        $this->assertStringContainsString('allowances', $res->json('message'));
        $this->assertDatabaseHas('currencies', ['code' => 'ZZZ']);
    }

    public function test_destroy_succeeds_for_unreferenced_currency(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $currency = $this->currency('ZZZ');

        $this->actingAs($super)->deleteJson("/api/currencies/{$currency->id}")->assertOk();
        $this->assertDatabaseMissing('currencies', ['code' => 'ZZZ']);
    }

    public function test_index_decorates_references_count(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $this->currency();       // USD — referenced by setUp company
        $this->currency('ZZZ');  // unreferenced

        $rows = collect($this->actingAs($super)->getJson('/api/currencies')->json('data'))
            ->keyBy('code');

        $this->assertGreaterThanOrEqual(1, $rows['USD']['references_count']);
        $this->assertSame(0, $rows['ZZZ']['references_count']);
    }

    // ---------------------------------------------------------------
    // C5 — write-side consumers validate exists + active
    // ---------------------------------------------------------------

    private function makeAdmin(array $attrs = []): User
    {
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);

        return $this->makeUser(['role' => 'admin', ...$attrs]);
    }

    private function allowancePayload(array $overrides = []): array
    {
        return [
            'name' => 'Transport', 'code' => 'TRN' . uniqid(),
            'type' => 'fixed', 'amount' => 10,
            'currency_code' => 'USD',
            'calculation_base' => 'basic_salary', 'status' => 'active',
            ...$overrides,
        ];
    }

    public function test_allowance_store_rejects_unknown_currency_code(): void
    {
        $admin = $this->makeAdmin();
        $this->currency('USD');

        $this->actingAs($admin)->postJson('/api/allowances', $this->allowancePayload([
            'currency_code' => 'ZZZ',
        ]))->assertUnprocessable()->assertJsonValidationErrors('currency_code');
    }

    public function test_allowance_store_rejects_inactive_currency(): void
    {
        $admin = $this->makeAdmin();
        $this->currency('USD');
        $this->currency('OLD', ['is_active' => false]);

        $this->actingAs($admin)->postJson('/api/allowances', $this->allowancePayload([
            'currency_code' => 'OLD',
        ]))->assertUnprocessable()->assertJsonValidationErrors('currency_code');
    }

    public function test_allowance_store_accepts_active_currency(): void
    {
        $admin = $this->makeAdmin();
        $this->currency('USD');

        $this->actingAs($admin)->postJson('/api/allowances', $this->allowancePayload())
            ->assertCreated();
    }

    public function test_allowance_update_grandfathers_its_own_deactivated_code(): void
    {
        $admin = $this->makeAdmin();
        $this->currency('USD');
        $old = $this->currency('OLD', ['is_active' => false]);

        // Record already holds OLD (written before deactivation).
        DB::table('allowances')->insert([
            'name' => 'Transport', 'code' => 'TRN', 'type' => 'fixed',
            'amount' => 10, 'currency_code' => 'OLD',
            'calculation_base' => 'basic_salary', 'status' => 'active',
            'company_id' => $this->company->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $allowanceId = DB::table('allowances')->where('code', 'TRN')->value('id');

        // Unrelated edit keeping OLD — grandfathered, must pass.
        $this->actingAs($admin)->putJson("/api/allowances/{$allowanceId}", $this->allowancePayload([
            'code' => 'TRN', 'currency_code' => 'OLD',
        ]))->assertOk();
    }

    public function test_allowance_update_rejects_switch_to_inactive_code(): void
    {
        $admin = $this->makeAdmin();
        $this->currency('USD');
        $this->currency('OLD', ['is_active' => false]);

        DB::table('allowances')->insert([
            'name' => 'Transport', 'code' => 'TRN', 'type' => 'fixed',
            'amount' => 10, 'currency_code' => 'USD',
            'calculation_base' => 'basic_salary', 'status' => 'active',
            'company_id' => $this->company->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $allowanceId = DB::table('allowances')->where('code', 'TRN')->value('id');

        $this->actingAs($admin)->putJson("/api/allowances/{$allowanceId}", $this->allowancePayload([
            'code' => 'TRN', 'currency_code' => 'OLD',
        ]))->assertUnprocessable()->assertJsonValidationErrors('currency_code');
    }

    public function test_company_update_rejects_unknown_default_currency(): void
    {
        $admin = $this->makeAdmin();
        $this->currency('USD');

        $this->actingAs($admin)->putJson("/api/companies/{$this->company->id}", [
            'name' => 'Test Company',
            'default_currency_code' => 'ZZZ',
        ])->assertUnprocessable()->assertJsonValidationErrors('default_currency_code');
    }

    // ---------------------------------------------------------------
    // C6 — write + audit are transaction-scoped
    // ---------------------------------------------------------------

    public function test_store_writes_created_audit_with_the_row(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);

        $this->actingAs($super)->postJson('/api/currencies', [
            'code' => 'EUR', 'name' => 'Euro',
        ])->assertCreated();

        $currency = Currency::where('code', 'EUR')->firstOrFail();
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'currency', 'action' => 'created',
            'subject_id' => $currency->id,
        ]);
    }

    public function test_destroy_writes_deleted_audit_with_the_row(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $currency = $this->currency('ZZZ');

        $this->actingAs($super)->deleteJson("/api/currencies/{$currency->id}")->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'currency', 'action' => 'deleted',
            'subject_name' => "Test ZZZ",
        ]);
    }

    // ---------------------------------------------------------------
    // C4 — is_active enforced on the picker feed
    // ---------------------------------------------------------------

    public function test_search_excludes_inactive_currencies(): void
    {
        $actor = $this->makeUser();
        $this->currency('USD');
        $this->currency('ZZZ', ['is_active' => false]);

        $codes = collect($this->actingAs($actor)->getJson('/api/currencies/search')->json('data'))
            ->pluck('code');

        $this->assertContains('USD', $codes);
        $this->assertNotContains('ZZZ', $codes);
    }

    public function test_lookup_still_resolves_inactive_currency_for_display(): void
    {
        $actor = $this->makeUser();
        $currency = $this->currency('ZZZ', ['is_active' => false]);

        $this->actingAs($actor)->getJson("/api/currencies/{$currency->id}/lookup")
            ->assertOk()
            ->assertJsonPath('data.code', 'ZZZ');
    }

    public function test_index_returns_inactive_rows_for_management(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $this->currency('ZZZ', ['is_active' => false]);

        $codes = collect($this->actingAs($super)->getJson('/api/currencies')->json('data'))
            ->pluck('code');

        $this->assertContains('ZZZ', $codes);
    }
}
