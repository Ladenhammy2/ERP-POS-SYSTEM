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
use Modules\SystemMonitor\Models\BlockedIp;
use Modules\SystemMonitor\Models\SystemAlert;
use Modules\SystemMonitor\Models\UserPresence;
use Tests\TestCase;

/**
 * SM1–SM4 — platform-level controls must not be reachable through
 * tenant-scoped system_monitor.* grants: IP bans enforce globally and
 * pre-auth, server alerts are platform state, presence kills are
 * branch-sliced for restricted managers.
 */
class SystemMonitorScopeTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private Branch $branchA;
    private Branch $branchB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'Co', 'is_active' => true]);
        $this->branchA = Branch::create(['company_id' => $this->company->id, 'name' => 'A', 'is_active' => true]);
        $this->branchB = Branch::create(['company_id' => $this->company->id, 'name' => 'B', 'is_active' => true]);

        SystemMonitorSeeder::seedPermissions();
    }

    private function userWith(array $codes, bool $restricted = false): User
    {
        $role = Role::create([
            'name' => 'Mon ' . uniqid(),
            'code' => 'mon_' . uniqid(),
            'status' => 'active',
            'company_id' => $this->company->id,
        ]);
        $role->permissions()->syncWithoutDetaching(Permission::whereIn('code', $codes)->pluck('id'));

        $user = User::factory()->create(['role' => $role->code]);
        if ($restricted) {
            $user->branches()->attach($this->branchA->id);
        } else {
            $user->companies()->attach($this->company->id);
        }

        return $user;
    }

    private function superadmin(): User
    {
        return User::factory()->create(['is_superadmin' => true]);
    }

    private function presenceRow(User $target, ?int $branchId): UserPresence
    {
        $sessionId = 'sess_' . bin2hex(random_bytes(8));
        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $target->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => now()->getTimestamp(),
        ]);

        return UserPresence::create([
            'session_id' => $sessionId,
            'user_id' => $target->id,
            'company_id' => $this->company->id,
            'branch_id' => $branchId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    // ── SM1: IP blocking is platform-only ────────────────────────────

    public function test_tenant_manager_cannot_ban_ip(): void
    {
        $mgr = $this->userWith(['system_monitor.manage']);

        $this->actingAs($mgr)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson('system-monitor/api/blocked-ips', [
                'ip_address' => '203.0.113.9',
                'reason' => 'test',
            ])->assertForbidden();

        $this->assertSame(0, BlockedIp::count());
    }

    public function test_tenant_manager_cannot_lift_foreign_block(): void
    {
        $mgr = $this->userWith(['system_monitor.manage']);
        $block = BlockedIp::create([
            'ip_address' => '198.51.100.7',
            'company_id' => $this->company->id,
            'reason' => 'test',
            'source' => 'manual',
        ]);

        $this->actingAs($mgr)
            ->withSession(['current_company_id' => $this->company->id])
            ->deleteJson("system-monitor/api/blocked-ips/{$block->id}")
            ->assertForbidden();

        $this->assertNull($block->fresh()->revoked_at);
    }

    public function test_superadmin_manages_blocks(): void
    {
        $admin = $this->superadmin();

        $res = $this->actingAs($admin)
            ->postJson('system-monitor/api/blocked-ips', [
                'ip_address' => '203.0.113.55',
                'reason' => 'abuse',
            ])->assertCreated();

        $block = BlockedIp::firstOrFail();
        $this->assertSame('203.0.113.55', $block->ip_address);

        $this->actingAs($admin)
            ->deleteJson("system-monitor/api/blocked-ips/{$block->id}")
            ->assertOk();

        $this->assertNotNull($block->fresh()->revoked_at);
    }

    public function test_blocklist_hides_attribution_from_tenant_viewers(): void
    {
        $viewer = $this->userWith(['system_monitor.view']);
        $other = Company::create(['name' => 'Other Tenant Co', 'is_active' => true]);

        BlockedIp::create([
            'ip_address' => '198.51.100.9',
            'company_id' => $other->id,
            'reason' => 'x',
            'source' => 'manual',
            'created_by' => $this->superadmin()->id,
        ]);

        $res = $this->actingAs($viewer)
            ->withSession(['current_company_id' => $this->company->id])
            ->getJson('system-monitor/api/blocked-ips')
            ->assertOk();

        $row = collect($res->json('data'))->firstWhere('ip_address', '198.51.100.9');
        $this->assertNotNull($row);
        $this->assertArrayNotHasKey('company_name', $row);
        $this->assertArrayNotHasKey('created_by_name', $row);
    }

    // ── SM2: server-level alerts are platform state ──────────────────

    public function test_tenant_cannot_acknowledge_server_alert(): void
    {
        $mgr = $this->userWith(['system_monitor.manage']);
        $alert = SystemAlert::create([
            'company_id' => null,
            'rule' => 'queue_backlog',
            'severity' => 'warning',
            'message' => 'Queue backlog high',
            'status' => 'open',
            'triggered_at' => now(),
        ]);

        $this->actingAs($mgr)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson("system-monitor/api/alerts/{$alert->id}/acknowledge")
            ->assertForbidden();

        $this->assertSame('open', $alert->fresh()->status);
    }

    public function test_tenant_acknowledges_own_company_alert(): void
    {
        $mgr = $this->userWith(['system_monitor.manage']);
        $alert = SystemAlert::create([
            'company_id' => $this->company->id,
            'rule' => 'new_device',
            'severity' => 'info',
            'message' => 'New device',
            'status' => 'open',
            'triggered_at' => now(),
        ]);

        $this->actingAs($mgr)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson("system-monitor/api/alerts/{$alert->id}/acknowledge")
            ->assertOk();

        $this->assertSame('acknowledged', $alert->fresh()->status);
    }

    public function test_tenant_cannot_touch_foreign_company_alert(): void
    {
        $mgr = $this->userWith(['system_monitor.manage']);
        $other = Company::create(['name' => 'Other', 'is_active' => true]);
        $alert = SystemAlert::create([
            'company_id' => $other->id,
            'rule' => 'new_ip',
            'severity' => 'info',
            'message' => 'x',
            'status' => 'open',
            'triggered_at' => now(),
        ]);

        $this->actingAs($mgr)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson("system-monitor/api/alerts/{$alert->id}/resolve")
            ->assertForbidden();
    }

    // ── SM3: restricted managers only kill in-slice sessions ─────────

    public function test_restricted_manager_cannot_kill_company_level_session(): void
    {
        $mgr = $this->userWith(['system_monitor.manage'], restricted: true);
        $victim = User::factory()->create();
        $victim->companies()->attach($this->company);
        $presence = $this->presenceRow($victim, null); // company-level session

        $this->actingAs($mgr)
            ->withSession([
                'current_company_id' => $this->company->id,
                'current_branch_id' => $this->branchA->id,
            ])
            ->deleteJson("system-monitor/api/presence/{$presence->id}")
            ->assertForbidden();

        $this->assertNotNull(UserPresence::find($presence->id));
    }

    public function test_restricted_manager_cannot_kill_foreign_branch_session(): void
    {
        $mgr = $this->userWith(['system_monitor.manage'], restricted: true);
        $victim = User::factory()->create();
        $victim->branches()->attach($this->branchB->id);
        $presence = $this->presenceRow($victim, $this->branchB->id);

        $this->actingAs($mgr)
            ->withSession([
                'current_company_id' => $this->company->id,
                'current_branch_id' => $this->branchA->id,
            ])
            ->deleteJson("system-monitor/api/presence/{$presence->id}")
            ->assertForbidden();
    }

    public function test_restricted_manager_kills_own_branch_session(): void
    {
        $mgr = $this->userWith(['system_monitor.manage'], restricted: true);
        $victim = User::factory()->create();
        $victim->branches()->attach($this->branchA->id);
        $presence = $this->presenceRow($victim, $this->branchA->id);

        $this->actingAs($mgr)
            ->withSession([
                'current_company_id' => $this->company->id,
                'current_branch_id' => $this->branchA->id,
            ])
            ->deleteJson("system-monitor/api/presence/{$presence->id}")
            ->assertOk();

        $this->assertNull(UserPresence::find($presence->id));
        $this->assertNull(DB::table('sessions')->where('id', $presence->session_id)->first());
    }
}
