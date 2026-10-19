<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * F8–F18 — expiring role grants, 403 information leakage, search-endpoint
 * gating, code-only role resolution, maker-checker on elevated grants,
 * transactional grant+audit, the audit hash chain, and decomposition of
 * the isAdmin() bypass into superadmin/platform-reserved tiers.
 */
class RoleGrantHardeningTest extends TestCase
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
            'password' => bcrypt('secret-pass-1'),
            'status' => 'active',
            ...$attrs,
        ]);
        if ($super !== null) {
            $user->forceFill(['is_superadmin' => (bool) $super])->save();
        }
        $user->companies()->attach($company ?? $this->company);

        return $user;
    }

    private function makeAdmin(array $attrs = []): User
    {
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);

        return $this->makeUser(['role' => 'admin', ...$attrs]);
    }

    // ---------------------------------------------------------------
    // F8 — time-boxed role grants
    // ---------------------------------------------------------------

    public function test_future_role_expiry_keeps_permissions_active(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $user = $this->makeUser(['role' => 'cashier']);
        $user->forceFill(['role_expires_at' => now()->addDays(7)])->save();

        $this->assertTrue($user->fresh()->hasPermission('sales.view'));
        $this->assertFalse($user->fresh()->roleGrantExpired());
    }

    public function test_expired_role_grant_resolves_to_no_permissions(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $user = $this->makeUser(['role' => 'cashier']);
        $user->forceFill(['role_expires_at' => now()->subHour()])->save();

        $fresh = $user->fresh();
        $this->assertTrue($fresh->roleGrantExpired());
        $this->assertNull($fresh->resolvedRole());
        $this->assertSame([], $fresh->permissionCodes());
        $this->assertFalse($fresh->hasPermission('sales.view'));
    }

    public function test_expired_admin_grant_loses_admin_bypass(): void
    {
        $admin = $this->makeAdmin();
        $admin->forceFill(['role_expires_at' => now()->subMinute()])->save();

        $this->assertFalse($admin->fresh()->isAdmin());
        $this->assertFalse($admin->fresh()->hasPermission('users.view'));
    }

    public function test_expired_grant_fails_at_http_layer(): void
    {
        $admin = $this->makeAdmin();
        $admin->forceFill(['role_expires_at' => now()->subMinute()])->save();

        $this->actingAs($admin)->getJson('/api/users')->assertForbidden();
    }

    public function test_null_expiry_is_permanent(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $user = $this->makeUser(['role' => 'cashier']);

        $this->assertNull($user->role_expires_at);
        $this->assertTrue($user->fresh()->hasPermission('sales.view'));
    }

    public function test_store_persists_role_expiry_for_direct_grants(): void
    {
        $admin = $this->makeAdmin();
        $role = $this->makeRole('temp-cashier', ['sales.view'], $this->company->id);

        $this->actingAs($admin)->postJson('/api/users', [
            'name' => 'Temp', 'email' => 'temp@x.com', 'password' => 'Secret123',
            'role' => $role->id, 'status' => 'active',
            'role_expires_at' => now()->addDays(30)->toDateTimeString(),
        ])->assertCreated();

        $this->assertNotNull(User::where('email', 'temp@x.com')->value('role_expires_at'));
    }

    // ---------------------------------------------------------------
    // F9 — no permission-name leakage in 403 bodies
    // ---------------------------------------------------------------

    public function test_forbidden_response_omits_required_permission_codes(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $cashier = $this->makeUser(['role' => 'cashier']);

        $response = $this->actingAs($cashier)->getJson('/api/users')->assertForbidden();

        $response->assertJsonMissingPath('required_permissions');
        $this->assertStringNotContainsString('users.view', $response->getContent());
        $this->assertSame(
            'You do not have permission to perform this action.',
            $response->json('message')
        );
    }

    // ---------------------------------------------------------------
    // F10 — search endpoints are not open enumerators
    // ---------------------------------------------------------------

    public function test_roles_search_requires_a_management_permission(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $this->makeRole('viewer', ['users.view']);
        $cashier = $this->makeUser(['role' => 'cashier']);
        $viewer = $this->makeUser(['role' => 'viewer']);

        $this->actingAs($cashier)->getJson('/api/roles/search')->assertForbidden();
        $this->actingAs($viewer)->getJson('/api/roles/search')->assertOk();
    }

    public function test_users_search_strips_email_from_unprivileged_callers(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $this->makeRole('viewer', ['users.view']);
        $cashier = $this->makeUser(['role' => 'cashier']);
        $viewer = $this->makeUser(['role' => 'viewer']);
        $this->makeUser(['role' => 'cashier', 'name' => 'Target Person', 'email' => 'target.p@x.com']);

        $lowRes = $this->actingAs($cashier)->getJson('/api/users/search?search=Target')->assertOk();
        $this->assertStringNotContainsString('target.p@x.com', $lowRes->getContent());

        $highRes = $this->actingAs($viewer)->getJson('/api/users/search?search=Target')->assertOk();
        $this->assertStringContainsString('target.p@x.com', $highRes->getContent());
    }

    public function test_users_search_denies_permissionless_sessions(): void
    {
        $this->makeRole('portal-user', []); // zero effective permissions
        $user = $this->makeUser(['role' => 'portal-user']);

        $this->actingAs($user)->getJson('/api/users/search')->assertForbidden();
    }

    // ---------------------------------------------------------------
    // F11 — code-only role resolution, no numeric fallback
    // ---------------------------------------------------------------

    public function test_numeric_role_value_resolves_to_no_role(): void
    {
        // A role row with id=1 exists — legacy code would have resolved
        // users.role='1' to it via the numeric fallback.
        $admin = $this->makeRole('admin');
        $this->assertSame(1, $admin->id);

        $user = $this->makeUser(['role' => '1']);

        $this->assertNull($user->fresh()->resolvedRole());
        $this->assertFalse($user->fresh()->isAdmin());
        $this->assertSame([], $user->fresh()->permissionCodes());
    }

    public function test_in_use_role_code_is_immutable(): void
    {
        $admin = $this->makeAdmin();
        $role = $this->makeRole('cashier', ['sales.view'], $this->company->id);
        $this->makeUser(['role' => 'cashier']);

        $this->actingAs($admin)->putJson("/api/roles/{$role->id}", [
            'name' => 'Cashier Renamed', 'code' => 'cashier-v2', 'status' => 'active',
        ])->assertForbidden();

        $this->assertSame('cashier', $role->fresh()->code);
    }

    // ---------------------------------------------------------------
    // F13 — maker-checker on elevated role grants
    // ---------------------------------------------------------------

    /** Elevated fixture: expense.pay is an exact-match sensitive code → queues. */
    private function elevatedRole(): Role
    {
        return $this->makeRole('fin-approver', ['expense.pay'], $this->company->id);
    }

    public function test_elevated_grant_queues_and_pending_user_has_no_access(): void
    {
        $this->makeRole('usr-mgr', ['users.create', 'users.edit', 'expense.pay']);
        $requester = $this->makeUser(['role' => 'usr-mgr']);
        $role = $this->elevatedRole();

        $this->actingAs($requester)->postJson('/api/users', [
            'name' => 'Elevated', 'email' => 'elev@x.com', 'password' => 'Secret123',
            'role' => $role->id, 'status' => 'active',
        ])->assertCreated()->assertJsonPath('role_pending_approval', true);

        $target = User::where('email', 'elev@x.com')->firstOrFail();
        $this->assertSame('__pending__', $target->role);
        $this->assertSame('fin-approver', $target->pending_role);
        $this->assertSame($requester->id, $target->role_change_requested_by);
        $this->assertSame([], $target->permissionCodes());

        // The permissionless-login gate keeps the account dead until approved.
        $this->postJson('/api/login', [
            'email' => 'elev@x.com', 'password' => 'Secret123',
        ])->assertForbidden();
    }

    public function test_requester_cannot_approve_own_grant(): void
    {
        $this->makeRole('usr-mgr', ['users.create', 'users.edit', 'expense.pay']);
        $requester = $this->makeUser(['role' => 'usr-mgr']);
        $role = $this->elevatedRole();

        $this->actingAs($requester)->postJson('/api/users', [
            'name' => 'Elevated', 'email' => 'elev2@x.com', 'password' => 'Secret123',
            'role' => $role->id, 'status' => 'active',
        ])->assertCreated();

        $target = User::where('email', 'elev2@x.com')->firstOrFail();

        $this->actingAs($requester)->postJson("/api/users/{$target->id}/approve-role")
            ->assertForbidden();

        $this->assertSame('__pending__', $target->fresh()->role);
    }

    public function test_different_authorized_user_approves_pending_grant(): void
    {
        $this->makeRole('usr-mgr', ['users.create', 'users.edit', 'expense.pay']);
        $this->makeRole('checker', ['users.edit', 'expense.pay']);
        $requester = $this->makeUser(['role' => 'usr-mgr']);
        $approver = $this->makeUser(['role' => 'checker']);
        $role = $this->elevatedRole();

        $expiresAt = now()->addDays(10)->toDateTimeString();
        $this->actingAs($requester)->postJson('/api/users', [
            'name' => 'Elevated', 'email' => 'elev3@x.com', 'password' => 'Secret123',
            'role' => $role->id, 'status' => 'active', 'role_expires_at' => $expiresAt,
        ])->assertCreated();

        $target = User::where('email', 'elev3@x.com')->firstOrFail();

        $this->actingAs($approver)->postJson("/api/users/{$target->id}/approve-role")
            ->assertOk();

        $fresh = $target->fresh();
        $this->assertSame('fin-approver', $fresh->role);
        $this->assertNull($fresh->pending_role);
        $this->assertNotNull($fresh->role_expires_at);
        $this->assertSame($approver->id, $fresh->role_granted_by);
        $this->assertTrue($fresh->hasPermission('expense.pay'));

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'user',
            'action' => 'role_approved',
            'subject_id' => $target->id,
            'user_id' => $approver->id,
        ]);
    }

    public function test_approver_must_independently_satisfy_assignability(): void
    {
        $this->makeRole('usr-mgr', ['users.create', 'users.edit', 'expense.pay']);
        $this->makeRole('bare-editor', ['users.edit']); // lacks expense.pay
        $requester = $this->makeUser(['role' => 'usr-mgr']);
        $weakApprover = $this->makeUser(['role' => 'bare-editor']);
        $role = $this->elevatedRole();

        $this->actingAs($requester)->postJson('/api/users', [
            'name' => 'Elevated', 'email' => 'elev4@x.com', 'password' => 'Secret123',
            'role' => $role->id, 'status' => 'active',
        ])->assertCreated();

        $target = User::where('email', 'elev4@x.com')->firstOrFail();

        // The approver holds users.edit (route gate passes) but cannot grant
        // permissions they don't hold themselves.
        $this->actingAs($weakApprover)->postJson("/api/users/{$target->id}/approve-role")
            ->assertForbidden();

        $this->assertSame('__pending__', $target->fresh()->role);
    }

    public function test_rejection_clears_pending_and_keeps_current_role(): void
    {
        $this->makeRole('usr-mgr', ['users.create', 'users.edit', 'expense.pay']);
        $this->makeRole('cashier', ['sales.view'], $this->company->id);
        $this->makeRole('checker', ['users.edit']);
        $requester = $this->makeUser(['role' => 'usr-mgr']);
        $rejector = $this->makeUser(['role' => 'checker']);
        $elevated = $this->elevatedRole();

        $target = $this->makeUser(['role' => 'cashier', 'email' => 'rej@x.com']);

        // A role update to the elevated role queues instead of applying.
        $this->actingAs($requester)->putJson("/api/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email,
            'role' => $elevated->id, 'status' => 'active',
        ])->assertOk()->assertJsonPath('role_pending_approval', true);

        $this->assertSame('cashier', $target->fresh()->role);
        $this->assertSame('fin-approver', $target->fresh()->pending_role);

        $this->actingAs($rejector)->postJson("/api/users/{$target->id}/reject-role")
            ->assertOk();

        $fresh = $target->fresh();
        $this->assertSame('cashier', $fresh->role);
        $this->assertNull($fresh->pending_role);
        $this->assertTrue($fresh->hasPermission('sales.view'));

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'user',
            'action' => 'role_rejected',
            'subject_id' => $target->id,
        ]);

        // And a change to a non-elevated role the requester can grant
        // applies immediately — no queue.
        $basicRole = $this->makeRole('basic', ['users.edit'], $this->company->id);
        $this->actingAs($requester)->putJson("/api/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email,
            'role' => $basicRole->id, 'status' => 'active',
        ])->assertOk()->assertJsonPath('role_pending_approval', false);

        $this->assertSame('basic', $target->fresh()->role);
    }

    public function test_unauthorized_user_cannot_approve(): void
    {
        $this->makeRole('usr-mgr', ['users.create', 'users.edit', 'expense.pay']);
        $this->makeRole('sales-clerk', ['sales.view']);
        $requester = $this->makeUser(['role' => 'usr-mgr']);
        $outsider = $this->makeUser(['role' => 'sales-clerk']);
        $role = $this->elevatedRole();

        $this->actingAs($requester)->postJson('/api/users', [
            'name' => 'Elevated', 'email' => 'elev5@x.com', 'password' => 'Secret123',
            'role' => $role->id, 'status' => 'active',
        ])->assertCreated();

        $target = User::where('email', 'elev5@x.com')->firstOrFail();

        // Route gate: approve-role requires users.edit.
        $this->actingAs($outsider)->postJson("/api/users/{$target->id}/approve-role")
            ->assertForbidden();
    }

    // ---------------------------------------------------------------
    // F14 — grant + audit are atomic
    // ---------------------------------------------------------------

    public function test_role_update_rolls_back_when_audit_write_fails(): void
    {
        $admin = $this->makeAdmin();
        $this->makeRole('cashier', ['sales.view'], $this->company->id);
        $this->makeRole('stock-role', ['sales.view'], $this->company->id);
        $stockRole = Role::where('code', 'stock-role')->firstOrFail();
        $target = $this->makeUser(['role' => 'cashier']);

        $auditBefore = AuditLog::count();

        // Simulate a failed audit insert mid-transaction — the whole grant
        // must roll back, not land half-applied.
        AuditLog::creating(function () {
            throw new \RuntimeException('audit storage failed');
        });

        $this->actingAs($admin)->putJson("/api/users/{$target->id}", [
            'name' => 'Should Not Persist', 'email' => $target->email,
            'role' => $stockRole->id, 'status' => 'active',
        ])->assertStatus(500);

        $fresh = $target->fresh();
        $this->assertSame('cashier', $fresh->role);
        $this->assertNotSame('Should Not Persist', $fresh->name);
        $this->assertSame($auditBefore, AuditLog::count());
    }

    // ---------------------------------------------------------------
    // F15a — tamper-evident audit hash chain
    // ---------------------------------------------------------------

    private ?int $auditUserId = null;

    private function makeAuditRow(string $description, ?int $companyId = null): AuditLog
    {
        // audit_logs.user_id is a real FK — reuse one actor per test.
        $this->auditUserId ??= $this->makeUser(['role' => 'x'])->id;

        return AuditLog::create([
            'company_id' => $companyId ?? $this->company->id,
            'user_id' => $this->auditUserId,
            'module' => 'test',
            'action' => 'created',
            'description' => $description,
        ]);
    }

    public function test_audit_rows_form_a_hash_chain(): void
    {
        $first = $this->makeAuditRow('first');
        $second = $this->makeAuditRow('second');
        $third = $this->makeAuditRow('third');

        $this->assertSame(str_repeat('0', 64), $first->prev_hash);
        $this->assertSame($first->row_hash, $second->prev_hash);
        $this->assertSame($second->row_hash, $third->prev_hash);
        $this->assertEquals(64, strlen($first->row_hash));

        $result = AuditLog::verifyChain();
        $this->assertTrue($result['ok']);
        $this->assertSame(3, $result['checked']);
    }

    public function test_chain_survives_cross_company_rows(): void
    {
        $other = Company::create(['name' => 'Other', 'is_active' => true, 'default_currency_code' => 'USD']);

        $a = $this->makeAuditRow('co-a', $this->company->id);
        $b = $this->makeAuditRow('co-b', $other->id);

        $this->assertSame($a->row_hash, $b->prev_hash);
        $this->assertTrue(AuditLog::verifyChain()['ok']);
    }

    public function test_payload_tampering_breaks_verification(): void
    {
        $this->makeAuditRow('a');
        $victim = $this->makeAuditRow('b');
        $this->makeAuditRow('c');

        // Direct DB write — bypasses the model, simulating an attacker with
        // table access editing history.
        DB::table('audit_logs')->where('id', $victim->id)
            ->update(['description' => 'forged']);

        $result = AuditLog::verifyChain();
        $this->assertFalse($result['ok']);
        $this->assertSame($victim->id, $result['first_bad_id']);
    }

    public function test_row_deletion_breaks_verification(): void
    {
        $this->makeAuditRow('a');
        $victim = $this->makeAuditRow('b');
        $this->makeAuditRow('c');

        DB::table('audit_logs')->where('id', $victim->id)->delete();

        $result = AuditLog::verifyChain();
        $this->assertFalse($result['ok']);
    }

    public function test_json_key_order_does_not_false_positive(): void
    {
        // MySQL normalizes JSON key order; the canonical payload must make
        // creation-time and re-read hashing agree.
        $uid = $this->makeUser(['role' => 'x'])->id;
        AuditLog::create([
            'company_id' => $this->company->id,
            'user_id' => $uid,
            'module' => 'test',
            'action' => 'updated',
            'description' => 'json row',
            'old_values' => ['zeta' => 1, 'alpha' => 2],
            'new_values' => ['beta' => 3, 'gamma' => 4],
        ]);

        $this->assertTrue(AuditLog::verifyChain()['ok']);
    }

    public function test_verify_chain_command_reports_integrity(): void
    {
        $this->makeAuditRow('a');
        $victim = $this->makeAuditRow('b');

        $this->assertSame(0, Artisan::call('audit:verify-chain'));

        DB::table('audit_logs')->where('id', $victim->id)->update(['module' => 'tampered']);

        $this->assertSame(1, Artisan::call('audit:verify-chain'));
    }

    // ---------------------------------------------------------------
    // F18 — isAdmin() no longer grants platform-reserved capabilities
    // ---------------------------------------------------------------

    public function test_tenant_admin_cannot_exercise_platform_permissions(): void
    {
        $admin = $this->makeAdmin();

        $this->assertTrue($admin->hasPermission('users.view'));      // tenant tier — still bypassed
        $this->assertFalse($admin->hasPermission('backup.download')); // platform tier
        $this->assertFalse($admin->hasPermission('companies.create'));
        $this->assertFalse($admin->hasPermission('permissions.manage'));
    }

    public function test_explicit_platform_grant_is_inert_for_tenant_users(): void
    {
        $this->makeRole('backup-tech', ['backup.download']);
        $user = $this->makeUser(['role' => 'backup-tech']);

        $this->assertFalse($user->fresh()->hasPermission('backup.download'));
        $this->assertSame([], $user->fresh()->permissionCodes());
    }

    public function test_superadmin_still_holds_everything(): void
    {
        $super = $this->makeAdmin(['is_superadmin' => true]);

        $this->assertTrue($super->fresh()->hasPermission('backup.download'));
        $this->assertTrue($super->fresh()->hasPermission('companies.create'));
        $this->assertTrue($super->fresh()->hasPermission('users.view'));
    }

    public function test_permission_index_hides_platform_codes_from_tenants(): void
    {
        Permission::firstOrCreate(['code' => 'backup.download'], ['name' => 'x', 'status' => 'active']);
        Permission::firstOrCreate(['code' => 'sales.view'], ['name' => 'y', 'status' => 'active']);

        $admin = $this->makeAdmin();
        $codes = $this->actingAs($admin)->getJson('/api/permissions')
            ->assertOk()->json('data.*.code');

        $this->assertNotContains('backup.download', $codes);
        $this->assertContains('sales.view', $codes);

        $super = $this->makeAdmin(['is_superadmin' => true]);
        $superCodes = $this->actingAs($super)->getJson('/api/permissions')
            ->assertOk()->json('data.*.code');

        $this->assertContains('backup.download', $superCodes);
    }

    public function test_tenant_admin_cannot_attach_platform_permission_to_role(): void
    {
        $admin = $this->makeAdmin();
        $role = $this->makeRole('tenant-role', [], $this->company->id);
        $perm = Permission::firstOrCreate(
            ['code' => 'backup.download'],
            ['name' => 'x', 'status' => 'active']
        );

        $this->actingAs($admin)->postJson('/api/permissions/assign', [
            'role_id' => $role->id,
            'permission_ids' => [$perm->id],
        ])->assertForbidden();

        $this->assertCount(0, $role->fresh()->permissions);
    }

    public function test_tenant_admin_cannot_create_permission_definitions(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->postJson('/api/permissions', [
            'name' => 'Backdoor', 'code' => 'backdoor.access', 'status' => 'active',
        ])->assertForbidden();

        $super = $this->makeAdmin(['is_superadmin' => true]);
        $this->actingAs($super)->postJson('/api/permissions', [
            'name' => 'Backdoor', 'code' => 'backdoor.access', 'status' => 'active',
        ])->assertCreated();
    }
}
