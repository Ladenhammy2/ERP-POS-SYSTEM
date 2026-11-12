<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\HRMbot\AttendanceDevice;
use App\Models\HRMbot\AttendanceEvent;
use App\Models\HRMbot\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * POST api/devices/events is dual-mode: device.auth mints _device_id from
 * an X-Device-Key, while session users pass straight through. A session
 * caller must never be able to name another tenant's device by id and
 * write punches into that company.
 */
class DeviceIngestTenantTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name): Company
    {
        return Company::create(['name' => $name, 'is_active' => true, 'default_currency_code' => 'USD']);
    }

    private function makeEmployee(Company $company): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_number' => 'E-'.uniqid(),
            'first_name' => 'Ann', 'last_name' => 'Lee',
            'email' => 'ann.'.uniqid().'@x.com',
            'job_title' => 'Clerk', 'status' => 'active',
            'salary_1' => 1000, 'currency_1' => 'USD',
        ]);
    }

    private function makeDevice(Company $company): AttendanceDevice
    {
        return AttendanceDevice::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'name' => 'Front kiosk',
            'device_type' => 'KIOSK',
            'api_key' => Str::random(60),
            'is_active' => true,
        ]);
    }

    public function test_session_user_cannot_ingest_through_foreign_device_id(): void
    {
        $companyA = $this->makeCompany('Tenant A');
        $companyB = $this->makeCompany('Tenant B');
        $foreignDevice = $this->makeDevice($companyB);
        $foreignEmployee = $this->makeEmployee($companyB);

        $actor = User::factory()->create(['role' => 'admin']);
        $actor->companies()->attach($companyA);

        $res = $this->actingAs($actor)
            ->withSession(['current_company_id' => $companyA->id])
            ->postJson('/api/devices/events', [
                'device_type' => 'KIOSK',
                '_device_id' => $foreignDevice->id,
                'events' => [['employee_id' => $foreignEmployee->id, 'event_type' => 'CLOCK_IN']],
            ]);

        $res->assertOk();
        $this->assertSame(0, (int) $res->json('ingested'));
        $this->assertSame(0, AttendanceEvent::withoutGlobalScopes()
            ->where('company_id', $companyB->id)->count());
        $this->assertNull($foreignDevice->fresh()->last_seen_at);
    }

    public function test_device_key_caller_still_ingests_into_its_own_company(): void
    {
        $company = $this->makeCompany('Tenant A');
        $device = $this->makeDevice($company);
        $employee = $this->makeEmployee($company);

        $res = $this->withHeaders(['X-Device-Key' => $device->api_key])
            ->postJson('/api/devices/events', [
                'device_type' => 'KIOSK',
                'events' => [['employee_id' => $employee->id, 'event_type' => 'CLOCK_IN']],
            ]);

        $res->assertOk();
        $this->assertSame(1, (int) $res->json('ingested'));
        $this->assertSame(1, AttendanceEvent::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('employee_id', $employee->id)->count());
    }
}
