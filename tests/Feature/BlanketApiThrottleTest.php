<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Role;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\SystemMonitor\Database\Seeders\SystemMonitorSeeder;
use Tests\TestCase;

/**
 * ApiRateLimit coverage: module-prefixed endpoints get the same
 * per-user read/write ceilings as core `api/*`, while routes declaring
 * their own throttle keep their dedicated budget.
 */
class BlanketApiThrottleTest extends TestCase
{
    use RefreshDatabase;

    private function monitorUser(): User
    {
        SystemMonitorSeeder::seedPermissions();
        $company = Company::create([
            'name' => 'Co ' . uniqid(),
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $role = Role::create(['name' => 'Mon ' . uniqid(), 'code' => 'mon_' . uniqid(), 'status' => 'active']);
        $role->permissions()->syncWithoutDetaching(
            Permission::where('code', 'system_monitor.view')->pluck('id')
        );
        $user = User::factory()->create(['role' => $role->code]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return $user;
    }

    /** A module GET endpoint gets the api-read ceiling (120/min per user)
     *  even though its prefix escapes the bare api-prefix path check. */
    public function test_module_get_endpoint_gets_api_read_headers(): void
    {
        $user = $this->monitorUser();

        $res = $this->actingAs($user)
            ->withSession(['current_company_id' => $user->companies->first()->id])
            ->getJson('system-monitor/api/overview');

        $res->assertOk();
        $res->assertHeader('X-RateLimit-Limit', '120');
    }

    /** A route that declares its own throttle keeps that budget — pulse
     *  shows its 20/min limiter, not the blanket api-write 60. */
    public function test_route_with_own_throttle_is_not_double_limited(): void
    {
        $user = $this->monitorUser();

        $res = $this->actingAs($user)
            ->withSession(['current_company_id' => $user->companies->first()->id])
            ->postJson('system-monitor/api/pulse', ['page' => 'x']);

        $res->assertNoContent();
        $res->assertHeader('X-RateLimit-Limit', '20');
    }

    /** The device limiter is wired on the ingest route — the throttle runs
     *  ahead of device.auth, so a keyless flood gets its 30/min budget
     *  counted before the api_key lookup happens. */
    public function test_device_events_endpoint_carries_device_limiter(): void
    {
        $res = $this->postJson('/api/devices/events', ['device_type' => 'KIOSK', 'events' => []]);

        $res->assertHeader('X-RateLimit-Limit', '30'); // throttle:device ran
        $this->assertContains($res->getStatusCode(), [401, 422]); // auth/validation downstream
    }

    /** Guest-reachable endpoints the per-user blanket can't key carry
     *  their own per-IP limits. */
    public function test_guest_surfaces_carry_their_own_limits(): void
    {
        $this->postJson('/api/logout')->assertOk()->assertHeader('X-RateLimit-Limit', '20');

        $this->getJson('superadmin/api/packages/public')->assertHeader('X-RateLimit-Limit', '60');
        $this->getJson('superadmin/api/register/options')->assertHeader('X-RateLimit-Limit', '60');

        $token = str_repeat('x', 32); // well-formed but unknown
        $this->get("crm/unsubscribe/{$token}")->assertHeader('X-RateLimit-Limit', '30');
        $this->post("crm/unsubscribe/{$token}")->assertHeader('X-RateLimit-Limit', '10');
    }

    /** The unsubscribe POST budget actually bites: #11 within a minute 429s. */
    public function test_unsubscribe_post_is_capped(): void
    {
        $token = str_repeat('y', 32);
        for ($i = 0; $i < 10; $i++) {
            $this->post("crm/unsubscribe/{$token}")->assertOk();
        }
        $this->post("crm/unsubscribe/{$token}")->assertStatus(429);
    }
}
