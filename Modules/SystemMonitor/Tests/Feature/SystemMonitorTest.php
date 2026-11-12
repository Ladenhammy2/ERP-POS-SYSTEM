<?php

namespace Modules\SystemMonitor\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\SystemMonitor\Database\Seeders\SystemMonitorSeeder;
use Tests\TestCase;

class SystemMonitorTest extends TestCase
{
    use RefreshDatabase;

    private function company(array $attrs = []): Company
    {
        return Company::create(array_merge([
            'name' => 'Co ' . uniqid(),
            'is_active' => true,
            'default_currency_code' => 'USD',
        ], $attrs));
    }

    /** Non-admin user whose role grants exactly the given codes. */
    private function viewer(array $codes, ?int $branchId = null): User
    {
        $role = Role::create([
            'name' => 'Monitor ' . uniqid(),
            'code' => 'monitor_' . uniqid(),
            'status' => 'active',
        ]);
        $ids = Permission::whereIn('code', $codes)->pluck('id');
        $role->permissions()->syncWithoutDetaching($ids);

        $user = User::factory()->create(['role' => $role->code]);

        return $user;
    }

    private function sessionRow(User $user, int $lastActivity, string $id = null): string
    {
        $id = $id ?? ('sess_' . bin2hex(random_bytes(8)));
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => $lastActivity,
        ]);

        return $id;
    }

    protected function setUp(): void
    {
        parent::setUp();
        SystemMonitorSeeder::seedPermissions();
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('system-monitor/api/overview')->assertStatus(401);
    }

    public function test_users_without_monitor_permission_are_denied(): void
    {
        $company = $this->company();
        $user = $this->viewer(['sales.view']); // an unrelated grant
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('system-monitor/api/overview')
            ->assertStatus(403);
    }

    public function test_overview_counts_only_in_window_sessions(): void
    {
        $company = $this->company();
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);
        $admin->is_superadmin = true;
        $admin->save();

        $peer = User::factory()->create();
        $peer->companies()->attach($company);

        // One live session (inside the active window), one stale one.
        $this->sessionRow($peer, now()->getTimestamp() - 30);
        $this->sessionRow($peer, now()->getTimestamp() - 3600);

        $res = $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('system-monitor/api/overview');

        $res->assertOk();
        $this->assertGreaterThanOrEqual(1, $res->json('kpis.online_users'));
    }

    public function test_pulse_writes_presence_for_current_session(): void
    {
        $company = $this->company();
        $user = User::factory()->create();
        $user->companies()->attach($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('system-monitor/api/pulse', ['page' => 'pos.terminal'])
            ->assertNoContent();

        $this->assertDatabaseHas('sm_user_presence', [
            'user_id' => $user->id,
            'company_id' => $company->id,
            'page' => 'pos.terminal',
        ]);
    }

    public function test_force_logout_requires_manage_and_revokes_session(): void
    {
        $company = $this->company();
        Session::put('current_company_id', $company->id);

        $target = User::factory()->create();
        $target->companies()->attach($company);
        $sessionId = $this->sessionRow($target, now()->getTimestamp());
        DB::table('sm_user_presence')->insert([
            'session_id' => $sessionId,
            'user_id' => $target->id,
            'company_id' => $company->id,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $presenceId = DB::table('sm_user_presence')->where('session_id', $sessionId)->value('id');

        // view-only: denied
        $viewer = $this->viewer(['system_monitor.view']);
        $viewer->companies()->attach($company);
        $this->actingAs($viewer)
            ->withSession(['current_company_id' => $company->id])
            ->deleteJson("system-monitor/api/presence/{$presenceId}")
            ->assertStatus(403);
        $this->assertDatabaseHas('sessions', ['id' => $sessionId]);

        // manage: allowed — session + presence gone, audit row written
        $manager = $this->viewer(['system_monitor.manage']);
        $manager->companies()->attach($company);
        $this->actingAs($manager)
            ->withSession(['current_company_id' => $company->id])
            ->deleteJson("system-monitor/api/presence/{$presenceId}")
            ->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
        $this->assertDatabaseMissing('sm_user_presence', ['session_id' => $sessionId]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'system_monitor',
            'action' => 'session_revoked',
            'subject_id' => $target->id,
        ]);
    }

    public function test_branch_restricted_viewer_sees_only_their_branches(): void
    {
        $company = $this->company();
        $branchA = Branch::create(['company_id' => $company->id, 'name' => 'A', 'is_active' => true]);
        $branchB = Branch::create(['company_id' => $company->id, 'name' => 'B', 'is_active' => true]);

        // Restricted viewer: system_monitor.view + only branch A.
        $viewer = $this->viewer(['system_monitor.view']);
        $viewer->branches()->attach($branchA);
        $viewer->companies()->attach($company);

        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $sessA = $this->sessionRow($userA, now()->getTimestamp());
        $sessB = $this->sessionRow($userB, now()->getTimestamp());

        foreach ([[$sessA, $userA, $branchA->id], [$sessB, $userB, $branchB->id]] as [$sid, $u, $bid]) {
            DB::table('sm_user_presence')->insert([
                'session_id' => $sid, 'user_id' => $u->id,
                'company_id' => $company->id, 'branch_id' => $bid,
                'first_seen_at' => now(), 'last_seen_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $res = $this->actingAs($viewer)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('system-monitor/api/presence');

        $res->assertOk();
        $ids = collect($res->json('rows'))->pluck('user.id');
        $this->assertContains($userA->id, $ids);
        $this->assertNotContains($userB->id, $ids);
    }

    public function test_collector_writes_metrics_and_raises_failed_login_alert(): void
    {
        $company = $this->company();

        // 4 Wr0ng!x attempts (login_failed) + 2 locked refusals
        // (login_denied) — the rule counts both denial flavours.
        for ($i = 0; $i < 4; $i++) {
            DB::table('audit_logs')->insert([
                'company_id' => $company->id,
                'user_id' => null,
                'module' => 'auth',
                'action' => 'login_failed',
                'description' => 'bad password',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        for ($i = 0; $i < 2; $i++) {
            DB::table('audit_logs')->insert([
                'company_id' => $company->id,
                'user_id' => null,
                'module' => 'auth',
                'action' => 'login_denied',
                'description' => 'denied',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->artisan('system-monitor:collect')->assertExitCode(0);

        $this->assertDatabaseHas('sm_system_metrics', ['company_id' => null]);
        $this->assertDatabaseHas('sm_system_metrics', ['company_id' => $company->id]);
        $this->assertDatabaseHas('sm_system_alerts', [
            'rule' => 'failed_logins',
            'company_id' => $company->id,
            'status' => 'open',
        ]);
    }

    public function test_new_device_and_ip_logins_raise_alerts_once(): void
    {
        $company = $this->company();
        $user = User::factory()->create();
        $user->companies()->attach($company);

        // The listener reads request() — drive it via the bound request.
        $req = request();
        $req->server->set('REMOTE_ADDR', '10.0.0.1');
        $req->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/120 Safari/537.36');
        $login = fn () => event(new \Illuminate\Auth\Events\Login('web', $user, false));

        // First-ever login records the baseline device silently.
        $login();
        $this->assertDatabaseHas('sm_known_devices', [
            'user_id' => $user->id,
            'agent_label' => 'Chrome on Windows',
        ]);
        $this->assertDatabaseMissing('sm_system_alerts', ['rule' => 'new_device']);

        // New signature (Firefox), same IP → new_device alert + audit.
        $req->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; rv:121.0) Gecko Firefox/121.0');
        $login();
        $this->assertDatabaseHas('sm_system_alerts', [
            'rule' => 'new_device',
            'company_id' => $company->id,
            'severity' => 'warning',
            'status' => 'open',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'auth',
            'action' => 'login_new_device',
            'subject_id' => $user->id,
        ]);

        // Repeating on the same device refreshes, not duplicates.
        $login();
        $this->assertSame(1, DB::table('sm_system_alerts')->where('rule', 'new_device')->count());

        // Known device arriving on a never-seen IP → new_ip info alert.
        $req->server->set('REMOTE_ADDR', '10.9.9.9');
        $login();
        $this->assertDatabaseHas('sm_system_alerts', [
            'rule' => 'new_ip',
            'company_id' => $company->id,
            'severity' => 'info',
            'status' => 'open',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'auth',
            'action' => 'login_new_ip',
            'subject_id' => $user->id,
        ]);
    }

    private function failedLogins(int $companyId, string $ip, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            DB::table('audit_logs')->insert([
                'company_id' => $companyId,
                'user_id' => null,
                'module' => 'auth',
                'action' => 'login_failed',
                'description' => 'bad password',
                'ip_address' => $ip,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function test_failed_login_burst_auto_bans_ip_and_middleware_blocks(): void
    {
        $company = $this->company();
        $badIp = '203.0.113.9';

        $this->failedLogins($company->id, $badIp, (int) config('systemmonitor.ip_blocking.ban_threshold'));

        $this->artisan('system-monitor:collect')->assertExitCode(0);

        $this->assertDatabaseHas('sm_blocked_ips', [
            'ip_address' => $badIp,
            'source' => 'auto',
            'revoked_at' => null,
        ]);
        $this->assertDatabaseHas('sm_system_alerts', ['rule' => 'ip_blocked', 'status' => 'open']);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'system_monitor',
            'action' => 'ip_blocked',
            'subject_name' => $badIp,
        ]);

        // The web-group middleware refuses the banned IP before auth —
        // 403, not the usual 401.
        $this->assertTrue(app(\Modules\SystemMonitor\Services\IpBlockService::class)->isBlocked($badIp));

        $json = ['HTTP_ACCEPT' => 'application/json'];
        $this->call('GET', 'system-monitor/api/overview', [], [], [], ['REMOTE_ADDR' => $badIp] + $json)
            ->assertStatus(403);

        // An unrelated IP reaches normal auth handling (401 unauthenticated).
        $this->call('GET', 'system-monitor/api/overview', [], [], [], ['REMOTE_ADDR' => '203.0.113.10'] + $json)
            ->assertStatus(401);

        // Auto bans stop sign-in attempts only — a user already signed in
        // behind the same (carrier-NAT) address keeps working.
        $signedIn = User::factory()->create(['role' => 'admin']);
        $signedIn->companies()->attach($company);
        $this->actingAs($signedIn)->withSession(['current_company_id' => $company->id])
            ->call('GET', 'system-monitor/api/overview', [], [], [], ['REMOTE_ADDR' => $badIp] + $json)
            ->assertOk();
    }

    /** A manual ban is a full block — signed-in users on the IP are refused too. */
    public function test_manual_ban_blocks_signed_in_users_too(): void
    {
        $company = $this->company();
        $ip = '198.51.100.20';
        app(\Modules\SystemMonitor\Services\IpBlockService::class)->ban($ip, 'abuse', 'manual', $company->id);

        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        $this->actingAs($user)->withSession(['current_company_id' => $company->id])
            ->call('GET', 'system-monitor/api/overview', [], [], [], ['REMOTE_ADDR' => $ip, 'HTTP_ACCEPT' => 'application/json'])
            ->assertStatus(403);

        // An auto re-ban never downgrades the manual block to guest-only.
        app(\Modules\SystemMonitor\Services\IpBlockService::class)->ban($ip, 'burst', 'auto', $company->id, 30);
        $this->assertSame('manual', DB::table('sm_blocked_ips')->where('ip_address', $ip)->value('source'));
    }

    /** Several different users signed in from the IP = a shared network
     *  (carrier NAT / office): never auto-banned, flagged for a human. */
    public function test_shared_network_is_not_auto_banned(): void
    {
        $company = $this->company();
        $sharedIp = '102.0.2.50';

        foreach (range(1, 3) as $i) {
            $u = User::factory()->create();
            DB::table('audit_logs')->insert([
                'company_id' => $company->id, 'user_id' => $u->id, 'module' => 'auth',
                'action' => 'login', 'description' => 'ok', 'ip_address' => $sharedIp,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->failedLogins($company->id, $sharedIp, (int) config('systemmonitor.ip_blocking.ban_threshold'));

        $this->artisan('system-monitor:collect')->assertExitCode(0);

        $this->assertDatabaseMissing('sm_blocked_ips', ['ip_address' => $sharedIp]);
        $this->assertDatabaseHas('sm_system_alerts', ['rule' => 'shared_ip_burst', 'status' => 'open']);
    }

    /** The allowlist takes CIDR ranges — a whole office/carrier range is exempt. */
    public function test_cidr_allowlist_exempts_a_range(): void
    {
        config(['systemmonitor.ip_blocking.allowlist' => ['41.90.0.0/16']]);
        $svc = app(\Modules\SystemMonitor\Services\IpBlockService::class);

        $this->assertTrue($svc->isAllowlisted('41.90.77.3'));
        $this->assertFalse($svc->isAllowlisted('41.91.0.1'));
        $this->assertNull($svc->ban('41.90.77.3', 'x', 'manual'));
    }

    /** "New location" is per network, not per IP: a carrier rotating the
     *  phone inside its pool is quiet, and Wi-Fi ↔ mobile data toggling
     *  alerts once per network — never on every switch. Phones skip the
     *  network alert by default. */
    public function test_network_alerts_are_per_network_and_skip_phones(): void
    {
        $company = $this->company();
        $user = User::factory()->create();
        $user->companies()->attach($company);
        $req = request();
        $req->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/120 Safari/537.36');
        $loginFrom = function (string $ip) use ($req, $user) {
            $req->server->set('REMOTE_ADDR', $ip);
            event(new \Illuminate\Auth\Events\Login('web', $user, false));
        };
        $alerts = fn () => DB::table('sm_system_alerts')->where('rule', 'new_ip')->count();

        $loginFrom('41.90.12.7');   // baseline (office Wi-Fi)
        $loginFrom('41.90.200.1');  // same /16 — carrier/router rotation
        $this->assertSame(0, $alerts());

        $loginFrom('197.232.5.5');  // a genuinely new network → one alert
        $this->assertSame(1, $alerts());

        $loginFrom('41.90.3.3');    // back on Wi-Fi — known network
        $loginFrom('197.232.9.9');  // back on mobile — known network
        $this->assertSame(1, $alerts());

        // A phone on a brand-new network: recorded, not alerted (default).
        $req->headers->set('User-Agent', 'Mozilla/5.0 (Linux; Android 14; wv) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36');
        $loginFrom('105.160.1.1');
        $this->assertSame(1, $alerts());
        $this->assertDatabaseHas('sm_known_networks', ['user_id' => $user->id, 'network' => '105.160.0.0/16']);

        // ...unless mobile network alerts are switched on.
        config(['systemmonitor.device_trust.mobile_ip_alerts' => true]);
        $loginFrom('154.122.1.1');
        $this->assertSame(2, $alerts());
    }

    public function test_manual_ban_and_unban_endpoints(): void
    {
        $company = $this->company();
        // SM1 — manual bans enforce globally and pre-auth, so place/lift
        // is superadmin-only; tenant manage holders are refused.
        $manager = User::factory()->create(['is_superadmin' => true]);
        $tenantMgr = $this->viewer(['system_monitor.manage']);
        $tenantMgr->companies()->attach($company);
        $viewer = $this->viewer(['system_monitor.view']);
        $viewer->companies()->attach($company);
        $session = ['current_company_id' => $company->id];

        // View can read the list but cannot mutate it — and neither can a
        // tenant's monitor manager (platform-level control).
        $this->actingAs($viewer)->withSession($session)
            ->postJson('system-monitor/api/blocked-ips', ['ip_address' => '198.51.100.7'])
            ->assertStatus(403);
        $this->actingAs($tenantMgr)->withSession($session)
            ->postJson('system-monitor/api/blocked-ips', ['ip_address' => '198.51.100.7'])
            ->assertStatus(403);

        // Invalid + allowlisted input refused.
        $this->actingAs($manager)->withSession($session)
            ->postJson('system-monitor/api/blocked-ips', ['ip_address' => 'not-an-ip'])
            ->assertStatus(422);
        $this->actingAs($manager)->withSession($session)
            ->postJson('system-monitor/api/blocked-ips', ['ip_address' => '127.0.0.1'])
            ->assertStatus(422);

        $this->actingAs($manager)->withSession($session)
            ->postJson('system-monitor/api/blocked-ips', [
                'ip_address' => '198.51.100.7',
                'minutes' => 60,
                'reason' => 'Suspicious probing',
            ])->assertStatus(201);

        $this->assertDatabaseHas('sm_blocked_ips', [
            'ip_address' => '198.51.100.7',
            'source' => 'manual',
            'revoked_at' => null,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'system_monitor',
            'action' => 'ip_blocked',
            'subject_name' => '198.51.100.7',
        ]);

        $id = DB::table('sm_blocked_ips')->where('ip_address', '198.51.100.7')->value('id');
        $this->actingAs($manager)->withSession($session)
            ->deleteJson("system-monitor/api/blocked-ips/{$id}")
            ->assertOk();

        $this->assertNotNull(DB::table('sm_blocked_ips')->where('id', $id)->value('revoked_at'));
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'system_monitor',
            'action' => 'ip_unbanned',
            'subject_name' => '198.51.100.7',
        ]);
    }

    /** Numeric throttles key on sha1(user_id) — without a prefix every
     *  `throttle:N,M` route would share one counter. The `pulse.` prefix
     *  keeps the heartbeat's bucket to itself, so filling it must not
     *  throttle another prefixed endpoint. */
    public function test_numeric_throttle_buckets_are_isolated_per_route(): void
    {
        $company = $this->company();
        $user = User::factory()->create();
        $user->companies()->attach($company);
        $session = ['current_company_id' => $company->id];

        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($user)->withSession($session)
                ->postJson('system-monitor/api/pulse', ['page' => 'x'])
                ->assertNoContent();
        }
        // #21 exceeds pulse's 20/min — its OWN bucket.
        $this->actingAs($user)->withSession($session)
            ->postJson('system-monitor/api/pulse', ['page' => 'x'])
            ->assertStatus(429);

        // A different numeric-throttled route keeps its own bucket:
        // 422 (validation) proves the request passed its throttle;
        // 404 = Notifications module absent — either way, never 429.
        $res = $this->actingAs($user)->withSession($session)
            ->postJson('notifications/api/push-tokens', []);
        $this->assertNotSame(429, $res->getStatusCode());
    }
}
