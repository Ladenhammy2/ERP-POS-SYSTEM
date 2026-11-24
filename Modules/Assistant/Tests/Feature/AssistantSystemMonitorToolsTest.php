<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Support\ToolCatalog;
use Modules\SystemMonitor\Database\Seeders\SystemMonitorSeeder;
use Tests\TestCase;

class AssistantSystemMonitorToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Watch Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        SystemMonitorSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function scopedUser(Company $company, array $codes): User
    {
        static $n = 0;
        $n++;
        $role = Role::create(['name' => 'Mon ' . $n, 'code' => 'mon' . $n, 'status' => 'active', 'company_id' => $company->id]);
        foreach ($codes as $code) {
            $perm = \App\Models\Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        return $user;
    }

    private function sessionRow(User $user, int $lastActivity): string
    {
        $id = 'sess_' . bin2hex(random_bytes(8));
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '41.90.10.5',
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120 Safari/537.36',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => $lastActivity,
        ]);
        return $id;
    }

    private function presence(string $sessionId, User $user, int $companyId, ?int $branchId = null, ?string $page = 'pos.terminal'): void
    {
        DB::table('sm_user_presence')->insert([
            'session_id' => $sessionId,
            'user_id' => $user->id,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'ip_address' => '41.90.10.5',
            'page' => $page,
            'first_seen_at' => now()->subHour(),
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function register(Company $company, User $cashier, string $status = 'OPEN', string $no = 'T1'): void
    {
        DB::table('pos_registers')->insert([
            'company_id' => $company->id,
            'register_no' => $no,
            'user_id' => $cashier->id,
            'status' => $status,
            'opened_at' => now()->subHours(3),
            'closed_at' => $status === 'CLOSED' ? now()->subHour() : null,
            'opening_float' => 100,
            'expected_cash' => 540.50,
            'total_sales' => 1200.75,
            'total_refunds' => 40,
            'variance' => $status === 'CLOSED' ? -2.25 : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function alert(Company $company, string $rule, string $severity, string $status, string $message, ?int $companyId = null): void
    {
        DB::table('sm_system_alerts')->insert([
            'company_id' => $companyId === -1 ? null : ($companyId ?? $company->id),
            'rule' => $rule,
            'severity' => $severity,
            'message' => $message,
            'status' => $status,
            'triggered_at' => now()->subMinutes(10),
            'resolved_at' => $status === 'resolved' ? now()->subMinute() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ------------------------------------------------------------------

    public function test_overview_shows_kpis_and_server_panel(): void
    {
        [$actor, $company] = $this->context();
        $peer = $this->scopedUser($company, ['sales.view']);
        $sid = $this->sessionRow($peer, now()->getTimestamp() - 30);
        $this->presence($sid, $peer, $company->id);
        $this->register($company, $peer);
        $this->alert($company, 'disk_full', 'critical', 'open', 'Disk nearly full');

        $res = ToolCatalog::execute('system_monitor_overview', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('1 person online', $flat);
        $this->assertStringContainsString('till', $flat);
        $this->assertStringContainsString('alert', $flat);
        $this->assertStringContainsString('disk', $flat); // disk probe works on any OS
        $this->assertStringContainsString('PHP', $flat);
        foreach (['sm_user_presence', 'sm_system_alerts', 'pos_registers', 'last_activity', 'cpu_load', 'company_id', 'grand_total', 'sessions.id'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }
    }

    public function test_online_users_english_labels_and_windows(): void
    {
        [$actor, $company] = $this->context();
        $peer = $this->scopedUser($company, ['pos_terminal.view']);

        // Active session (30s ago) — presence says POS Terminal page.
        $sid = $this->sessionRow($peer, now()->getTimestamp() - 30);
        $this->presence($sid, $peer, $company->id, null, 'pos.terminal');

        // Idle session for a second user (10 min ago — inside the 15-min idle window).
        $idle = $this->scopedUser($company, ['sales.view']);
        $sid2 = $this->sessionRow($idle, now()->getTimestamp() - 600);
        $this->presence($sid2, $idle, $company->id);

        // Long-gone session (2h) — beyond the idle window, must not appear.
        $gone = $this->scopedUser($company, ['sales.view']);
        $this->sessionRow($gone, now()->getTimestamp() - 7200);

        $res = ToolCatalog::execute('list_online_users', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('active now', $flat);
        $this->assertStringContainsString('idle', $flat);
        $this->assertStringContainsString('POS Terminal', $flat); // nav key → label
        $this->assertStringContainsString('Chrome on Windows', $flat);
        $this->assertStringContainsString($peer->email, $flat);
        $this->assertStringNotContainsString($gone->email, $flat);
        foreach (['sm_user_presence', 'session_id', 'presence_id', 'last_activity', 'pos.terminal', 'user_agent'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        // Filters work.
        $res = ToolCatalog::execute('list_online_users', ['status' => 'idle'], $actor);
        $this->assertStringNotContainsString($peer->email, json_encode($res));
        $res = ToolCatalog::execute('list_online_users', ['search' => 'terminal'], $actor);
        $this->assertStringContainsString($peer->email, json_encode($res));
        $res = ToolCatalog::execute('list_online_users', ['search' => 'zzzz-nobody'], $actor);
        $this->assertStringContainsString('no live sessions', $res['summary']);
    }

    public function test_terminals_states_and_figures(): void
    {
        [$actor, $company] = $this->context();
        $cashier = $this->scopedUser($company, ['pos_terminal.view']);
        $this->sessionRow($cashier, now()->getTimestamp() - 20); // cashier live → online
        $this->register($company, $cashier, 'OPEN', 'T1');
        $this->register($company, $cashier, 'CLOSED', 'T2');

        $res = ToolCatalog::execute('list_pos_terminals', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('T1', $flat);
        $this->assertStringContainsString('online', $flat);
        $this->assertStringContainsString('offline', $flat);
        $this->assertStringContainsString('540.5', $flat);
        foreach (['pos_registers', 'register_no', 'expected_cash', 'total_sales', 'opening_float', 'last_activity', 'OPEN', 'CLOSED'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        $res = ToolCatalog::execute('list_pos_terminals', ['status' => 'offline'], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('T2', $flat);
        $this->assertStringNotContainsString('T1"', $flat);
    }

    public function test_alerts_list_filters_and_company_scope(): void
    {
        [$actor, $company] = $this->context();
        $this->alert($company, 'disk_full', 'critical', 'open', 'Disk nearly full — 95%');
        $this->alert($company, 'new_ip', 'info', 'resolved', 'Someone signed in from a new network');
        $this->alert($company, 'queue_backlog', 'warning', 'open', 'Jobs are backing up', -1); // server-level — tenants read it too

        // Another company's alert must be invisible.
        $other = Company::create(['name' => 'Other Co', 'is_active' => true]);
        $this->alert($company, 'failed_logins', 'warning', 'open', 'Foreign company alert text', $other->id);

        $res = ToolCatalog::execute('list_system_alerts', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('disk nearly full', $flat); // rule → English
        $this->assertStringContainsString('needs review', $flat);
        $this->assertStringContainsString('Jobs are backing up', $flat); // server-level readable
        $this->assertStringNotContainsString('Foreign company alert text', $flat);
        foreach (['sm_system_alerts', 'disk_full', 'queue_backlog', 'dedupe_key', 'triggered_at'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        $res = ToolCatalog::execute('list_system_alerts', ['status' => 'resolved'], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('new network', $flat);
        $this->assertStringNotContainsString('Disk nearly', $flat);

        $res = ToolCatalog::execute('list_system_alerts', ['severity' => 'critical'], $actor);
        $this->assertStringContainsString('Disk nearly', json_encode($res));

        $res = ToolCatalog::execute('list_system_alerts', ['status' => 'banana'], $actor);
        $this->assertStringContainsString('Unknown alert state', $res['summary']);
    }

    public function test_security_panel_locked_failed_blocked_events(): void
    {
        [$actor, $company] = $this->context();
        $locked = $this->scopedUser($company, ['sales.view']);
        DB::table('users')->where('id', $locked->id)->update([
            'locked_until' => now()->addHour(), 'failed_login_count' => 4, 'last_login_ip' => '41.90.10.9',
        ]);

        foreach (range(1, 3) as $i) {
            DB::table('audit_logs')->insert([
                'company_id' => $company->id, 'user_id' => null, 'module' => 'auth',
                'action' => 'login_failed', 'description' => 'bad password',
                'ip_address' => '203.0.113.9', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('audit_logs')->insert([
            'company_id' => $company->id, 'user_id' => $actor->id, 'module' => 'auth',
            'action' => 'login', 'description' => 'signed in', 'ip_address' => '41.90.10.5',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sm_blocked_ips')->insert([
            'ip_address' => '203.0.113.9', 'company_id' => $company->id,
            'reason' => '21 failed logins — auto-banned', 'source' => 'auto',
            'expires_at' => now()->addMinutes(30), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $res = ToolCatalog::execute('system_security_panel', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString($locked->email, $flat);
        $this->assertStringContainsString('203.0.113.9', $flat);
        $this->assertStringContainsString('automatic', $flat);
        $this->assertStringContainsString('failed sign-in burst', $flat);
        $this->assertStringContainsString('failed sign-in (wrong password)', $flat);
        $this->assertStringContainsString('signed in', $flat);
        foreach (['audit_logs', 'login_failed', 'sm_blocked_ips', 'locked_until', 'failed_login_count', 'last_login_ip'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }
    }

    public function test_blocked_ips_list(): void
    {
        [$actor, $company] = $this->context();
        DB::table('sm_blocked_ips')->insert([
            'ip_address' => '198.51.100.7', 'company_id' => $company->id,
            'reason' => 'Suspicious probing', 'source' => 'manual',
            'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sm_blocked_ips')->insert([
            'ip_address' => '203.0.113.44', 'company_id' => $company->id,
            'reason' => 'Burst', 'source' => 'auto', 'expires_at' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $res = ToolCatalog::execute('list_blocked_ips', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('198.51.100.7', $flat);
        $this->assertStringContainsString('set by an administrator', $flat);
        $this->assertStringContainsString('failed sign-in burst', $flat);
        $this->assertStringContainsString('until lifted', $flat);
        foreach (['sm_blocked_ips', 'ip_address', 'revoked_at', 'source'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        $res = ToolCatalog::execute('list_blocked_ips', ['search' => 'probing'], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('198.51.100.7', $flat);
        $this->assertStringNotContainsString('203.0.113.44', $flat);
    }

    public function test_metrics_summary(): void
    {
        [$actor, $company] = $this->context();
        foreach ([30, 20, 10] as $minAgo) {
            DB::table('sm_system_metrics')->insert([
                'company_id' => null, 'captured_at' => now()->subMinutes($minAgo),
                'cpu_load_1' => 1.5 + $minAgo / 100, 'mem_pct' => 60 + $minAgo / 10,
                'disk_used_pct' => 78, 'queue_pending' => 2, 'resp_ms_avg' => 120,
                'active_sessions' => 4,
            ]);
        }
        DB::table('sm_system_metrics')->insert([
            'company_id' => $company->id, 'captured_at' => now()->subMinutes(5),
            'active_users' => 3, 'open_registers' => 1, 'sales_last_min' => 2,
        ]);

        $res = ToolCatalog::execute('system_metrics', ['minutes' => 60], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('processor load', $flat);
        $this->assertStringContainsString('latest', $flat);
        $this->assertStringContainsString('peak', $flat);
        $this->assertStringContainsString('your company', $flat);
        $this->assertStringContainsString('3 people online', $flat);
        foreach (['cpu_load_1', 'sm_system_metrics', 'resp_ms_avg', 'mem_pct', 'company_id'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }
    }

    public function test_permissions_and_branch_scope(): void
    {
        [$actor, $company] = $this->context();
        $peer = $this->scopedUser($company, ['sales.view']);
        $sid = $this->sessionRow($peer, now()->getTimestamp() - 30);
        $this->presence($sid, $peer, $company->id);

        // Unrelated grant → refused by the gate.
        $outsider = $this->scopedUser($company, ['sales.view']);
        $res = ToolCatalog::execute('list_online_users', [], $outsider);
        $this->assertStringContainsString('do not have permission', $res['error']);

        // manage holder also reads (manage implies view).
        $manager = $this->scopedUser($company, ['system_monitor.manage']);
        $res = ToolCatalog::execute('list_online_users', [], $manager);
        $this->assertStringContainsString($peer->email, json_encode($res));

        // Branch-restricted viewer: only sessions at their own branch.
        $branchA = Branch::create(['company_id' => $company->id, 'name' => 'A', 'is_active' => true]);
        $branchB = Branch::create(['company_id' => $company->id, 'name' => 'B', 'is_active' => true]);
        $restricted = $this->scopedUser($company, ['system_monitor.view']);
        $restricted->branches()->attach($branchA);
        $userB = $this->scopedUser($company, ['sales.view']);
        $sidB = $this->sessionRow($userB, now()->getTimestamp() - 30);
        $this->presence($sidB, $userB, $company->id, $branchB->id);
        DB::table('sm_user_presence')->where('session_id', $sid)->update(['branch_id' => $branchA->id]);

        $res = ToolCatalog::execute('list_online_users', [], $restricted);
        $flat = json_encode($res);
        $this->assertStringContainsString($peer->email, $flat);   // branch A — visible
        $this->assertStringNotContainsString($userB->email, $flat); // branch B — hidden
    }

    // ------------------------------------------------------------------
    // Writes — alert workflow + force-logout (preview → confirm_token)
    // ------------------------------------------------------------------

    public function test_acknowledge_and_resolve_alert(): void
    {
        [$actor, $company] = $this->context();
        $manager = $this->scopedUser($company, ['system_monitor.manage']);
        $this->alert($company, 'queue_backlog', 'warning', 'open', 'Jobs are backing up');
        $alertId = DB::table('sm_system_alerts')->value('id');

        // Preview writes nothing and issues a token.
        $preview = ToolCatalog::execute('acknowledge_system_alert', ['alert' => 'queue'], $manager);
        $this->assertStringContainsString('PREVIEW ONLY', $preview['summary']);
        $this->assertStringContainsString('as seen', $preview['summary']);
        $token = $preview['data']['confirm_token'];
        $this->assertSame('open', DB::table('sm_system_alerts')->where('id', $alertId)->value('status'));

        // Wrong token → re-preview, still no write.
        $re = ToolCatalog::execute('acknowledge_system_alert', ['alert' => 'queue', 'confirm_token' => 'WRONG'], $manager);
        $this->assertTrue($re['data']['token_rejected']);
        $this->assertSame('open', DB::table('sm_system_alerts')->where('id', $alertId)->value('status'));

        // Confirm → the real transition: acknowledged + audit row.
        $done = ToolCatalog::execute('acknowledge_system_alert', ['alert' => 'queue', 'confirm_token' => $token], $manager);
        $this->assertStringContainsString('Marked as seen', $done['summary']);
        $this->assertSame('acknowledged', DB::table('sm_system_alerts')->where('id', $alertId)->value('status'));
        $this->assertSame($manager->id, (int) DB::table('sm_system_alerts')->where('id', $alertId)->value('acknowledged_by'));
        $this->assertDatabaseHas('audit_logs', ['module' => 'system_monitor', 'action' => 'alert_acknowledged', 'subject_id' => $alertId]);

        // Already acknowledged → refuses before any token.
        $again = ToolCatalog::execute('acknowledge_system_alert', ['alert' => 'queue'], $manager);
        $this->assertStringContainsString('already marked', $again['summary']);
        $this->assertArrayNotHasKey('data', $again);

        // Resolve — preview → confirm → resolved + audit row.
        $pv = ToolCatalog::execute('resolve_system_alert', ['alert' => 'queue'], $manager);
        $this->assertStringContainsString('resolve', $pv['summary']);
        $done = ToolCatalog::execute('resolve_system_alert', ['alert' => 'queue', 'confirm_token' => $pv['data']['confirm_token']], $manager);
        $this->assertStringContainsString('Resolved', $done['summary']);
        $this->assertSame('resolved', DB::table('sm_system_alerts')->where('id', $alertId)->value('status'));
        $this->assertDatabaseHas('audit_logs', ['module' => 'system_monitor', 'action' => 'alert_resolved', 'subject_id' => $alertId]);

        // Resolved alert refuses.
        $res = ToolCatalog::execute('resolve_system_alert', ['alert' => 'queue'], $manager);
        $this->assertStringContainsString('already resolved', $res['summary']);
    }

    public function test_alert_guards_server_level_and_scope(): void
    {
        [$actor, $company] = $this->context();
        $manager = $this->scopedUser($company, ['system_monitor.manage']);

        // Server-level alert — tenant sees it but cannot touch it.
        $this->alert($company, 'cpu_high', 'critical', 'open', 'Server CPU load high', -1);
        $res = ToolCatalog::execute('resolve_system_alert', ['alert' => 'cpu'], $manager);
        $this->assertStringContainsString('server-level', $res['summary']);
        $this->assertArrayNotHasKey('data', $res);
        $this->assertSame('open', DB::table('sm_system_alerts')->where('rule', 'cpu_high')->value('status'));

        // Foreign-company alert is invisible entirely.
        $other = Company::create(['name' => 'Elsewhere', 'is_active' => true]);
        $this->alert($company, 'register_idle', 'info', 'open', 'Foreign till alert', $other->id);
        $res = ToolCatalog::execute('acknowledge_system_alert', ['alert' => 'Foreign till'], $manager);
        $this->assertStringContainsString('No alert matching', $res['summary']);

        // Friendly rule label match — "till idle" reaches register_idle.
        $this->alert($company, 'register_idle', 'info', 'open', 'T2 cashier away 35 minutes');
        $res = ToolCatalog::execute('acknowledge_system_alert', ['alert' => 'till idle'], $manager);
        $this->assertStringContainsString('PREVIEW ONLY', $res['summary']);

        // Ambiguous ref lists candidates without minting a token.
        $this->alert($company, 'register_unclosed', 'warning', 'open', 'T5 open 18 hours');
        $res = ToolCatalog::execute('acknowledge_system_alert', ['alert' => 't'], $manager);
        $this->assertStringContainsString('Several alerts match', $res['summary']);
        $this->assertArrayNotHasKey('data', $res);
    }

    public function test_force_logout_single_and_all_sessions(): void
    {
        [$actor, $company] = $this->context();
        $manager = $this->scopedUser($company, ['system_monitor.manage']);
        $target = $this->scopedUser($company, ['sales.view']);

        // Two live sessions.
        $s1 = $this->sessionRow($target, now()->getTimestamp() - 30);
        $this->presence($s1, $target, $company->id, null, 'pos.terminal');
        $s2 = $this->sessionRow($target, now()->getTimestamp() - 600);
        $this->presence($s2, $target, $company->id, null, 'pos.sales');

        // Ambiguous — lists both, writes nothing.
        $res = ToolCatalog::execute('force_logout_session', ['who' => $target->name], $manager);
        $this->assertStringContainsString('live sessions', $res['summary']);
        $this->assertStringContainsString('POS Terminal', $res['summary']);
        $this->assertDatabaseHas('sessions', ['id' => $s1]);
        $this->assertDatabaseHas('sessions', ['id' => $s2]);

        // "which" picks one — preview → confirm.
        $pv = ToolCatalog::execute('force_logout_session', ['who' => $target->name, 'which' => 'terminal'], $manager);
        $this->assertStringContainsString('PREVIEW ONLY', $pv['summary']);
        $this->assertStringContainsString('signed out on their very next click', $pv['summary']);
        $done = ToolCatalog::execute('force_logout_session', ['who' => $target->name, 'which' => 'terminal', 'confirm_token' => $pv['data']['confirm_token']], $manager);
        $this->assertStringContainsString('signed out', $done['summary']);
        $this->assertDatabaseMissing('sessions', ['id' => $s1]);
        $this->assertDatabaseMissing('sm_user_presence', ['session_id' => $s1]);
        $this->assertDatabaseHas('sessions', ['id' => $s2]); // the other survives
        $this->assertDatabaseHas('audit_logs', ['module' => 'system_monitor', 'action' => 'session_revoked', 'subject_id' => $target->id]);

        // "all" ends the remainder.
        $pv = ToolCatalog::execute('force_logout_session', ['who' => $target->name, 'all' => true], $manager);
        $done = ToolCatalog::execute('force_logout_session', ['who' => $target->name, 'all' => true, 'confirm_token' => $pv['data']['confirm_token']], $manager);
        $this->assertStringContainsString('signed out', $done['summary']);
        $this->assertDatabaseMissing('sessions', ['id' => $s2]);

        // Nobody signed in → English, no token.
        $res = ToolCatalog::execute('force_logout_session', ['who' => $target->name], $manager);
        $this->assertStringContainsString('no live sessions', $res['summary']);
    }

    public function test_force_logout_scope_and_self_protection(): void
    {
        [$actor, $company] = $this->context();
        $manager = $this->scopedUser($company, ['system_monitor.manage']);

        // Foreign-company session → refused before a token.
        $foreign = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $other = Company::create(['name' => 'Elsewhere', 'is_active' => true]);
        $foreign->companies()->attach($other);
        $fsid = $this->sessionRow($foreign, now()->getTimestamp() - 30);
        $this->presence($fsid, $foreign, $other->id);
        $res = ToolCatalog::execute('force_logout_session', ['who' => $foreign->name], $manager);
        $this->assertStringContainsString('another company', $res['summary']);
        $this->assertDatabaseHas('sessions', ['id' => $fsid]);

        // Caller's own session → refused, session survives.
        $ownSid = session()->getId();
        DB::table('sessions')->insert([
            'id' => $ownSid, 'user_id' => $manager->id, 'ip_address' => '1.1.1.1',
            'user_agent' => 'x', 'payload' => base64_encode('a:0:{}'),
            'last_activity' => now()->getTimestamp(),
        ]);
        $res = ToolCatalog::execute('force_logout_session', ['who' => $manager->name], $manager);
        $this->assertStringContainsString('your own session', mb_strtolower($res['summary']));
        $this->assertDatabaseHas('sessions', ['id' => $ownSid]);

        // Restricted manager — a NULL-branch presence is untouchable.
        $branchA = Branch::create(['company_id' => $company->id, 'name' => 'A', 'is_active' => true]);
        $restricted = $this->scopedUser($company, ['system_monitor.manage']);
        $restricted->branches()->attach($branchA);
        $victim = $this->scopedUser($company, ['sales.view']);
        $vsid = $this->sessionRow($victim, now()->getTimestamp() - 30);
        $this->presence($vsid, $victim, $company->id, null, 'pos.home');
        $res = ToolCatalog::execute('force_logout_session', ['who' => $victim->name], $restricted);
        $this->assertStringContainsString('outside your branch access', $res['summary']);
        $this->assertDatabaseHas('sessions', ['id' => $vsid]);

        // Wrong permission — view cannot kick anyone.
        $viewer = $this->scopedUser($company, ['system_monitor.view']);
        $res = ToolCatalog::execute('force_logout_session', ['who' => $victim->name], $viewer);
        $this->assertStringContainsString('do not have permission', $res['error']);
    }

    public function test_block_and_unblock_ip(): void
    {
        [$actor, $company] = $this->context();
        $admin = User::factory()->create(['is_superadmin' => true, 'status' => 'active']);
        $manager = $this->scopedUser($company, ['system_monitor.manage']);

        // Tenant monitor manager — refused before any token, in English.
        $res = ToolCatalog::execute('block_ip_address', ['ip' => '41.90.10.5'], $manager);
        $this->assertStringContainsString('platform-level', $res['summary']);
        $this->assertArrayNotHasKey('data', $res);
        $this->assertDatabaseMissing('sm_blocked_ips', ['ip_address' => '41.90.10.5']);
        $res = ToolCatalog::execute('unblock_ip_address', ['ip' => '41.90.10.5'], $manager);
        $this->assertStringContainsString('platform-level', $res['summary']);

        // Validation mirrors the controller, in words.
        $res = ToolCatalog::execute('block_ip_address', ['ip' => 'not-an-ip'], $admin);
        $this->assertStringContainsString('not a valid address', $res['summary']);
        $res = ToolCatalog::execute('block_ip_address', ['ip' => '127.0.0.1'], $admin);
        $this->assertStringContainsString('never-block list', $res['summary']);

        // Preview writes nothing and carries the shared-network warning.
        $pv = ToolCatalog::execute('block_ip_address', ['ip' => '41.90.10.5', 'reason' => 'Credential stuffing'], $admin);
        $this->assertStringContainsString('PREVIEW ONLY', $pv['summary']);
        $this->assertStringContainsString('EVERYONE', $pv['summary']);
        $this->assertStringContainsString('signed in', $pv['summary']);
        $this->assertDatabaseMissing('sm_blocked_ips', ['ip_address' => '41.90.10.5']);

        $done = ToolCatalog::execute('block_ip_address', [
            'ip' => '41.90.10.5',
            'reason' => 'Credential stuffing',
            'confirm_token' => $pv['data']['confirm_token'],
        ], $admin);
        $this->assertStringContainsString('Blocked', $done['summary']);
        $this->assertDatabaseHas('sm_blocked_ips', [
            'ip_address' => '41.90.10.5', 'source' => 'manual', 'reason' => 'Credential stuffing',
        ]);

        // Already blocked — refused before a token.
        $res = ToolCatalog::execute('block_ip_address', ['ip' => '41.90.10.5'], $admin);
        $this->assertStringContainsString('already blocked', $res['summary']);
        $this->assertArrayNotHasKey('data', $res);

        // Unknown address refused.
        $res = ToolCatalog::execute('unblock_ip_address', ['ip' => '8.8.8.8'], $admin);
        $this->assertStringContainsString('No active block', $res['summary']);

        // Preview → confirm lifts the block.
        $pv = ToolCatalog::execute('unblock_ip_address', ['ip' => '41.90.10.5'], $admin);
        $this->assertStringContainsString('PREVIEW ONLY', $pv['summary']);
        $done = ToolCatalog::execute('unblock_ip_address', [
            'ip' => '41.90.10.5',
            'confirm_token' => $pv['data']['confirm_token'],
        ], $admin);
        $this->assertStringContainsString('Lifted', $done['summary']);
        $this->assertNotNull(DB::table('sm_blocked_ips')->where('ip_address', '41.90.10.5')->value('revoked_at'));
    }

    public function test_monitor_collect_task(): void
    {
        [$actor, $company] = $this->context();
        $manager = $this->scopedUser($company, ['system_monitor.manage']);
        $ops = $this->scopedUser($company, ['companies.edit']);

        // The per-task gate — an ops holder without the monitor grant gets
        // the English refusal and nothing runs.
        $res = ToolCatalog::execute('run_system_task', ['task' => 'system-monitor.collect'], $ops);
        $this->assertStringContainsString('system_monitor.manage', $res['summary']);
        $this->assertSame(0, DB::table('sm_system_metrics')->count());

        // Preview runs nothing; confirming runs the real collector.
        $pv = ToolCatalog::execute('run_system_task', ['task' => 'system-monitor.collect'], $manager);
        $this->assertStringContainsString('PREVIEW ONLY', $pv['summary']);
        $this->assertStringContainsString('Box-wide', $pv['summary']);
        $this->assertSame(0, DB::table('sm_system_metrics')->count());

        $done = ToolCatalog::execute('run_system_task', [
            'task' => 'system-monitor.collect',
            'confirm_token' => $pv['data']['confirm_token'],
        ], $manager);
        $this->assertSame(0, $done['data']['exit_code'], json_encode($done));
        $this->assertStringContainsString('completed', $done['summary']);
        $this->assertGreaterThan(0, DB::table('sm_system_metrics')->count());
    }
}
