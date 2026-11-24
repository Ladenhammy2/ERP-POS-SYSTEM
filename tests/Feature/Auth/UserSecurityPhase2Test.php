<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class UserSecurityPhase2Test extends TestCase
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

    private function makeRole(string $code, array $permissionCodes = []): Role
    {
        $role = Role::create(['name' => ucfirst($code), 'code' => $code, 'status' => 'active']);
        foreach ($permissionCodes as $permCode) {
            $perm = Permission::firstOrCreate(['code' => $permCode], ['name' => $permCode, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }

        return $role;
    }

    private function makeUser(array $attrs = []): User
    {
        $super = $attrs['is_superadmin'] ?? null;
        unset($attrs['is_superadmin']);

        $user = User::factory()->create([
            'password' => bcrypt('S3cr3t!1'),
            'status' => 'active',
            ...$attrs,
        ]);
        if ($super !== null) {
            $user->forceFill(['is_superadmin' => (bool) $super])->save();
        }
        $user->companies()->attach($this->company);

        return $user;
    }

    private function makeAdmin(array $attrs = []): User
    {
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);

        return $this->makeUser(['role' => 'admin', ...$attrs]);
    }

    // ---------------------------------------------------------------
    // U8 — cumulative account lockout
    // ---------------------------------------------------------------

    public function test_failed_logins_increment_counter_and_lock_at_threshold(): void
    {
        Config::set('security.lockout_threshold', 3);

        $this->makeRole('cashier', ['sales.view']);
        $user = $this->makeUser(['role' => 'cashier', 'email' => 'lock@x.com']);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/login', [
                'email' => 'lock@x.com',
                'password' => 'Wr0ng!x',
            ])->assertStatus(401);
        }

        $fresh = $user->fresh();
        $this->assertNotNull($fresh->locked_until);
        $this->assertTrue($fresh->locked_until->isFuture());
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'auth',
            'action' => 'account_locked',
            'user_id' => $user->id,
        ]);

        // Even the CORRECT password is refused while locked — but with the
        // identical 401 a bad password gets, so the lock can't be used to
        // confirm the account exists (anti-enumeration).
        $locked = $this->postJson('/api/login', [
            'email' => 'lock@x.com',
            'password' => 'S3cr3t!1',
        ])->assertStatus(401)
            ->assertJsonPath('message', 'Invalid credentials');

        $unknown = $this->postJson('/api/login', [
            'email' => 'nobody@x.com',
            'password' => 'S3cr3t!1',
        ])->assertStatus(401)
            ->assertJsonPath('message', 'Invalid credentials');

        // Body identical apart from the rotated csrf_token.
        $this->assertSame(
            $unknown->json('message'),
            $locked->json('message')
        );

        // The lock itself did not extend from the refused attempts.
        $this->assertEquals(
            $user->fresh()->locked_until->toDateTimeString(),
            $fresh->locked_until->toDateTimeString()
        );
    }

    public function test_lockout_window_escalates_on_repeat_trips(): void
    {
        Config::set('security.lockout_threshold', 3);
        Config::set('security.lockout_minutes', 30);

        $this->makeRole('cashier', ['sales.view']);
        $user = $this->makeUser(['role' => 'cashier', 'email' => 'esc@x.com']);

        // Each simulated "wave" is a separate minute — clear the targeted
        // email|ip throttle bucket so the per-minute limiter doesn't 429
        // what the test is trying to reach (the cumulative lock is under
        // test, not the throttle).
        $fail3 = function () {
            \Illuminate\Support\Facades\RateLimiter::clear(
                md5('login' . 'esc@x.com|127.0.0.1')
            );
            for ($i = 0; $i < 3; $i++) {
                $this->postJson('/api/login', [
                    'email' => 'esc@x.com',
                    'password' => 'Wr0ng!x',
                ])->assertStatus(401);
            }
        };

        // First trip → base 30 min, lock #1.
        $fail3();
        $fresh = $user->fresh();
        $this->assertSame(1, (int) $fresh->lockout_count);
        $this->assertEqualsWithDelta(30, now()->diffInMinutes($fresh->locked_until), 1);

        // Lock expires; attacker resumes → second trip doubles to 60 min.
        // (Direct update — forceFill on the stale model can dirty nothing.)
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $user->id)->update(['locked_until' => now()->subMinute()]);
        $fail3();
        $fresh = $user->fresh();
        $this->assertSame(2, (int) $fresh->lockout_count);
        $this->assertEqualsWithDelta(60, now()->diffInMinutes($fresh->locked_until), 1);

        // Third trip → 120 min (the 4× cap).
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $user->id)->update(['locked_until' => now()->subMinute()]);
        $fail3();
        $fresh = $user->fresh();
        $this->assertSame(3, (int) $fresh->lockout_count);
        $this->assertEqualsWithDelta(120, now()->diffInMinutes($fresh->locked_until), 1);

        // A real sign-in after expiry resets the escalation entirely.
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $user->id)->update(['locked_until' => now()->subMinute()]);
        $this->postJson('/api/login', [
            'email' => 'esc@x.com',
            'password' => 'S3cr3t!1',
        ])->assertOk();
        $this->assertSame(0, (int) $user->fresh()->lockout_count);
    }

    public function test_successful_login_resets_failed_counter(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $user = $this->makeUser(['role' => 'cashier', 'email' => 'ok@x.com']);
        $user->forceFill(['failed_login_count' => 5])->save();

        $this->postJson('/api/login', [
            'email' => 'ok@x.com',
            'password' => 'S3cr3t!1',
        ])->assertOk();

        $this->assertEquals(0, $user->fresh()->failed_login_count);
    }

    // ---------------------------------------------------------------
    // U13 — new-IP login anomaly audit
    // ---------------------------------------------------------------

    public function test_login_from_new_ip_writes_anomaly_audit(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $user = $this->makeUser(['role' => 'cashier', 'email' => 'ip@x.com']);
        $user->forceFill(['last_login_ip' => '10.9.9.9'])->save();

        $this->postJson('/api/login', [
            'email' => 'ip@x.com',
            'password' => 'S3cr3t!1',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'auth',
            'action' => 'login_new_ip',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
        ]);

        $row = \App\Models\HRMbot\AuditLog::where('action', 'login_new_ip')
            ->where('user_id', $user->id)->latest('id')->first();
        $this->assertSame(['last_login_ip' => '10.9.9.9'], $row->old_values);
        $this->assertSame(['last_login_ip' => '127.0.0.1'], $row->new_values);
    }

    // ---------------------------------------------------------------
    // Audit diffs never store credential material — create/update/delete
    // all pass the full getAttributes() dump; the AuditLog mutators scrub
    // password/remember_token before it reaches storage or the chain.
    // ---------------------------------------------------------------

    public function test_user_audit_diffs_never_store_credential_material(): void
    {
        $admin = $this->makeAdmin();
        $role = $this->makeRole('cashier', ['sales.view']);

        $rawDiff = function (string $action, int $subjectId, string $column) {
            return json_decode(\Illuminate\Support\Facades\DB::table('audit_logs')
                ->where('module', 'user')->where('action', $action)
                ->where('subject_id', $subjectId)->latest('id')->value($column), true);
        };

        // create — full attribute dump goes through the mutator.
        $this->actingAs($admin)->postJson('/api/users', [
            'name' => 'Audited User', 'email' => 'audited@x.com',
            'password' => 'Cr3ate!d', 'role' => $role->id, 'status' => 'active',
        ])->assertStatus(201);
        $created = User::where('email', 'audited@x.com')->firstOrFail();
        $createDiff = $rawDiff('created', $created->id, 'new_values');
        $this->assertSame('[redacted]', $createDiff['password']);
        $this->assertSame('[redacted]', $createDiff['remember_token']);
        $this->assertStringNotContainsString($created->password, json_encode($createDiff));

        // update — both sides of the diff.
        $this->actingAs($admin)->putJson("/api/users/{$created->id}", [
            'name' => 'Audited Renamed', 'email' => 'audited@x.com',
            'password' => 'N3w!pass', 'role' => $role->id, 'status' => 'active',
        ])->assertStatus(200);
        $this->assertSame('[redacted]', $rawDiff('updated', $created->id, 'new_values')['password']);
        $this->assertSame('[redacted]', $rawDiff('updated', $created->id, 'old_values')['password']);

        // delete — the old_values snapshot (deleted rows key off subject_name,
        // the subject itself is gone by the time the audit writes).
        $this->actingAs($admin)->deleteJson("/api/users/{$created->id}")->assertStatus(200);
        $deleteDiff = json_decode(\Illuminate\Support\Facades\DB::table('audit_logs')
            ->where('module', 'user')->where('action', 'deleted')
            ->where('subject_name', 'Audited Renamed')->latest('id')->value('old_values'), true);
        $this->assertSame('[redacted]', $deleteDiff['password']);
    }

    public function test_login_from_same_or_first_ip_does_not_flag(): void
    {
        $this->makeRole('cashier', ['sales.view']);

        // Same IP as last time — no anomaly row.
        $known = $this->makeUser(['role' => 'cashier', 'email' => 'same@x.com']);
        $known->forceFill(['last_login_ip' => '127.0.0.1'])->save();
        $this->postJson('/api/login', [
            'email' => 'same@x.com',
            'password' => 'S3cr3t!1',
        ])->assertOk();

        // First-ever login (last_login_ip null) — no anomaly row either.
        auth()->logout();
        session()->invalidate();
        $first = $this->makeUser(['role' => 'cashier', 'email' => 'first@x.com']);
        $this->postJson('/api/login', [
            'email' => 'first@x.com',
            'password' => 'S3cr3t!1',
        ])->assertOk();

        $this->assertSame(0, \App\Models\HRMbot\AuditLog::where('action', 'login_new_ip')->count());
    }

    // ---------------------------------------------------------------
    // U9 — last-admin protection
    // ---------------------------------------------------------------

    public function test_cannot_deactivate_companys_last_admin(): void
    {
        $actor = $this->makeAdmin();
        $adminRole = Role::where('code', 'admin')->first();

        $this->actingAs($actor)->putJson("/api/users/{$actor->id}", [
            'name' => $actor->name,
            'email' => $actor->email,
            'role' => $adminRole->id,
            'status' => 'inactive',
        ])->assertStatus(403);

        $this->assertDatabaseHas('users', ['id' => $actor->id, 'status' => 'active']);
    }

    public function test_cannot_delete_companys_last_admin(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->deleteJson("/api/users/{$admin->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'deleted_at' => null]);
    }

    public function test_admin_can_be_deactivated_when_another_admin_exists(): void
    {
        $admin = $this->makeAdmin();
        $second = $this->makeAdmin();
        $adminRole = Role::where('code', 'admin')->first();

        $this->actingAs($admin)->putJson("/api/users/{$second->id}", [
            'name' => $second->name,
            'email' => $second->email,
            'role' => $adminRole->id,
            'status' => 'inactive',
        ])->assertOk();

        $this->assertEquals('inactive', $second->fresh()->status);
    }

    public function test_cannot_demote_companys_last_admin(): void
    {
        $admin = $this->makeAdmin();
        $cashierRole = $this->makeRole('cashier', ['sales.view']);

        $this->actingAs($admin)->putJson("/api/users/{$admin->id}", [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => $cashierRole->id,
            'status' => 'active',
        ])->assertStatus(403);

        $this->assertEquals('admin', $admin->fresh()->role);
    }

    public function test_cannot_deactivate_last_superadmin(): void
    {
        $super = $this->makeAdmin(['is_superadmin' => true]);
        $other = $this->makeAdmin();
        $adminRole = Role::where('code', 'admin')->first();

        $this->actingAs($other)->putJson("/api/users/{$super->id}", [
            'name' => $super->name,
            'email' => $super->email,
            'role' => $adminRole->id,
            'status' => 'inactive',
        ])->assertStatus(403); // also blocked: non-superadmin can't touch superadmin
    }

    // ---------------------------------------------------------------
    // U10 — is_superadmin is not mass-assignable
    // ---------------------------------------------------------------

    public function test_is_superadmin_not_mass_assignable(): void
    {
        $user = User::create([
            'name' => 'Sneaky',
            'email' => 'sneaky@x.com',
            'password' => 'Wh@t3vr',
            'is_superadmin' => true,
        ]);

        $this->assertFalse((bool) $user->fresh()->is_superadmin);
    }

    // ---------------------------------------------------------------
    // U11 — users.role stores the role code
    // ---------------------------------------------------------------

    public function test_created_user_stores_role_code_not_id(): void
    {
        $admin = $this->makeAdmin();
        $role = $this->makeRole('cashier', ['sales.view']);

        $this->actingAs($admin)->postJson('/api/users', [
            'name' => 'New Cashier',
            'email' => 'cashier2@x.com',
            'password' => 'In1t!al',
            'role' => $role->id,
            'status' => 'active',
        ])->assertStatus(201);

        $created = User::where('email', 'cashier2@x.com')->firstOrFail();
        $this->assertSame('cashier', $created->role);
        $this->assertSame('cashier', $created->resolvedRole()->code);
    }

    // ---------------------------------------------------------------
    // U13 — login metadata
    // ---------------------------------------------------------------

    public function test_successful_login_stamps_last_login_metadata(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $user = $this->makeUser(['role' => 'cashier', 'email' => 'meta@x.com']);
        $this->assertNull($user->last_login_at);

        $this->postJson('/api/login', [
            'email' => 'meta@x.com',
            'password' => 'S3cr3t!1',
        ])->assertOk();

        $fresh = $user->fresh();
        $this->assertNotNull($fresh->last_login_at);
        $this->assertEquals('127.0.0.1', $fresh->last_login_ip);
    }
}
