<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\HRMbot\AttendanceCorrection;
use App\Models\HRMbot\AttendanceDaily;
use App\Models\HRMbot\AttendanceEvent;
use App\Models\HRMbot\AttendanceException;
use App\Models\HRMbot\AttendanceTimesheet;
use App\Models\HRMbot\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantAttendanceReadToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function member(Company $company, array $permCodes = []): User
    {
        $uniq = substr(md5(uniqid('', true)), 0, 8);
        $role = Role::create(['name' => 'Staff-' . $uniq, 'code' => 'staff-' . $uniq, 'status' => 'active', 'company_id' => $company->id]);
        foreach ($permCodes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        return $user;
    }

    private function employee(User $user, string $first = 'Emp'): Employee
    {
        return Employee::create([
            'employee_number' => 'E' . rand(10000, 99999),
            'first_name' => $first, 'last_name' => 'Test',
            'email' => strtolower($first) . rand(1000, 9999) . '@test.local',
            'job_title' => 'Tester', 'salary_1' => 0, 'currency_1' => 'USD',
            'user_id' => $user->id,
            'status' => 'active',
        ]);
    }

    private function daily(Employee $emp, array $over = []): AttendanceDaily
    {
        return AttendanceDaily::create(array_merge([
            'employee_id' => $emp->id,
            'work_date' => now()->toDateString(),
            'status' => 'PRESENT',
            'approval_status' => 'PENDING',
            'first_in' => now()->setTime(8, 5),
            'last_out' => now()->setTime(17, 10),
            'worked_minutes' => 480,
            'late_minutes' => 5,
            'overtime_minutes' => 10,
            'recording_method' => 'POSITIVE',
        ], $over));
    }

    // =====================================================================

    public function test_today_dashboard_and_daily_log(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u, 'Alice');
        $this->daily($emp);
        AttendanceEvent::create([
            'employee_id' => $emp->id, 'event_type' => 'CLOCK_IN',
            'event_time' => now()->setTime(8, 5), 'source' => 'BIOMETRIC', 'timezone' => 'UTC',
            'verification_method' => 'FINGERPRINT',
        ]);

        $today = ToolCatalog::execute('attendance_today', [], $actor);
        $this->assertStringContainsString('1 present', $today['summary']);
        $this->assertStringContainsString('Alice Test', json_encode($today));
        $this->assertStringContainsString('clock-in', json_encode($today));
        $this->assertStringContainsString('biometric device', json_encode($today));
        $this->assertStringNotContainsString('CLOCK_IN', json_encode($today));
        $this->assertStringNotContainsString('BIOMETRIC', json_encode($today));

        $log = ToolCatalog::execute('attendance_daily_log', ['employee' => 'Alice'], $actor);
        $this->assertStringContainsString('present', json_encode($log));
        $this->assertStringContainsString('awaiting review', json_encode($log));
        $this->assertStringNotContainsString('PRESENT', json_encode($log));
        $this->assertStringNotContainsString('PENDING', json_encode($log));
        $this->assertStringNotContainsString('worked_minutes', json_encode($log));
        $this->assertStringContainsString('8h 0m', json_encode($log)); // 480 min → words

        // Status filter accepts English.
        $late = ToolCatalog::execute('attendance_daily_log', ['status' => 'late'], $actor);
        $this->assertStringContainsString('0 days', $late['summary']);
        $present = ToolCatalog::execute('attendance_daily_log', ['status' => 'present'], $actor);
        $this->assertStringContainsString('1 day', $present['summary']);
    }

    public function test_employee_attendance_day(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u, 'Alice');
        $this->daily($emp, ['work_date' => '2026-01-10']);

        $res = ToolCatalog::execute('employee_attendance_day', ['employee' => 'Alice', 'date' => '2026-01-10'], $actor);
        $this->assertStringContainsStringIgnoringCase('present', $res['summary']);
        $this->assertStringContainsString('8h 0m', $res['summary']);
        $this->assertStringNotContainsString('PRESENT', json_encode($res));

        $none = ToolCatalog::execute('employee_attendance_day', ['employee' => 'Alice', 'date' => '2026-02-01'], $actor);
        $this->assertStringContainsStringIgnoringCase('No attendance record', $none['summary']);
    }

    public function test_event_log_translations_and_filters(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u, 'Alice');
        AttendanceEvent::create([
            'employee_id' => $emp->id, 'event_type' => 'CLOCK_OUT',
            'event_time' => now()->setTime(17, 30), 'source' => 'RFID', 'timezone' => 'UTC',
            'verification_method' => 'RFID',
        ]);
        AttendanceEvent::create([
            'employee_id' => $emp->id, 'event_type' => 'CLOCK_IN',
            'event_time' => now()->setTime(8, 0), 'source' => 'WEB', 'timezone' => 'UTC',
            'verification_method' => 'GPS',
        ]);

        $all = ToolCatalog::execute('attendance_event_log', [], $actor);
        $out = json_encode($all);
        $this->assertStringContainsString('card reader', $out);
        $this->assertStringContainsString('web clock', $out);
        $this->assertStringContainsString('clock-out', $out);
        $this->assertStringContainsString('location', $out);
        foreach (['CLOCK_OUT', 'CLOCK_IN', 'RFID', 'WEB', 'GPS', 'event_type', 'event_time', 'verification_method'] as $banned) {
            $this->assertStringNotContainsString($banned, $out, "leaked {$banned}");
        }

        $kind = ToolCatalog::execute('attendance_event_log', ['kind' => 'clock-out'], $actor);
        $this->assertStringContainsString('1 punch', $kind['summary']);
        $src = ToolCatalog::execute('attendance_event_log', ['source' => 'card reader'], $actor);
        $this->assertStringContainsString('1 punch', $src['summary']);
    }

    public function test_corrections_queue(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u, 'Alice');
        AttendanceCorrection::create([
            'employee_id' => $emp->id, 'correction_type' => 'MISSING_PUNCH',
            'target_date' => '2026-01-10', 'requested_event_type' => 'CLOCK_OUT',
            'requested_time' => '2026-01-10 17:30:00', 'reason' => 'Forgot to clock out',
            'status' => 'PENDING',
        ]);
        AttendanceCorrection::create([
            'employee_id' => $emp->id, 'correction_type' => 'STATUS_OVERRIDE',
            'target_date' => '2026-01-09', 'requested_status' => 'PRESENT',
            'reason' => 'Was on site', 'status' => 'APPROVED',
        ]);

        $res = ToolCatalog::execute('attendance_corrections', [], $actor);
        $out = json_encode($res);
        $this->assertStringContainsString('2 corrections', $res['summary']);
        $this->assertStringContainsString('1 still waiting for review', $res['summary']);
        $this->assertStringContainsString('a missing punch', $out);
        $this->assertStringContainsString('clock-out', $out);
        $this->assertStringContainsString('mark the day present', $out);
        $this->assertStringContainsString('waiting for review', $out);
        foreach (['MISSING_PUNCH', 'STATUS_OVERRIDE', 'CLOCK_OUT', 'PENDING', 'APPROVED', 'correction_type', 'target_date', 'requested_event_type'] as $banned) {
            $this->assertStringNotContainsString($banned, $out, "leaked {$banned}");
        }

        $pending = ToolCatalog::execute('attendance_corrections', ['status' => 'pending'], $actor);
        $this->assertStringContainsString('1 correction', $pending['summary']);
        $approved = ToolCatalog::execute('attendance_corrections', ['status' => 'approved'], $actor);
        $this->assertStringContainsString('1 correction', $approved['summary']);
    }

    public function test_exceptions_queue(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u, 'Alice');
        AttendanceException::create([
            'employee_id' => $emp->id, 'exception_type' => 'LATE_ARRIVAL',
            'exception_date' => '2026-01-10', 'severity' => 'MEDIUM', 'status' => 'OPEN',
        ]);
        AttendanceException::create([
            'employee_id' => $emp->id, 'exception_type' => 'OUTSIDE_SCHEDULE',
            'exception_date' => '2026-01-11', 'severity' => 'HIGH', 'status' => 'RESOLVED',
        ]);

        $res = ToolCatalog::execute('attendance_exceptions', [], $actor);
        $out = json_encode($res);
        $this->assertStringContainsString('2 exceptions', $res['summary']);
        $this->assertStringContainsString('1 still open', $res['summary']);
        $this->assertStringContainsString('arrived late', $out);
        $this->assertStringContainsString('punched outside schedule', $out);
        foreach (['LATE_ARRIVAL', 'OUTSIDE_SCHEDULE', 'exception_type', 'exception_date'] as $banned) {
            $this->assertStringNotContainsString($banned, $out, "leaked {$banned}");
        }

        $open = ToolCatalog::execute('attendance_exceptions', ['status' => 'open'], $actor);
        $this->assertStringContainsString('1 exception', $open['summary']);
        $sev = ToolCatalog::execute('attendance_exceptions', ['severity' => 'high'], $actor);
        $this->assertStringContainsString('1 exception', $sev['summary']);
    }

    public function test_timesheets(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u, 'Alice');
        AttendanceTimesheet::create([
            'employee_id' => $emp->id,
            'period_start' => '2026-01-01', 'period_end' => '2026-01-15',
            'total_worked_minutes' => 4320, 'total_overtime_minutes' => 90,
            'days_present' => 9, 'days_absent' => 1, 'days_on_leave' => 1,
            'lock_status' => 'LOCKED',
        ]);

        $res = ToolCatalog::execute('attendance_timesheets', ['employee' => 'Alice'], $actor);
        $out = json_encode($res);
        $this->assertStringContainsString('1 timesheet', $res['summary']);
        $this->assertStringContainsString('locked for payroll', $out);
        $this->assertStringContainsString('72h 0m', $out); // 4320 min
        $this->assertStringContainsString('1h 30m', $out); // overtime
        foreach (['LOCKED', 'lock_status', 'total_worked_minutes', 'period_start', 'days_present'] as $banned) {
            $this->assertStringNotContainsString($banned, $out, "leaked {$banned}");
        }

        $locked = ToolCatalog::execute('attendance_timesheets', ['lock_status' => 'locked'], $actor);
        $this->assertStringContainsString('1 timesheet', $locked['summary']);
        $open = ToolCatalog::execute('attendance_timesheets', ['lock_status' => 'open'], $actor);
        $this->assertStringContainsString('0 timesheet', $open['summary']);
    }

    public function test_permission_gates(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company);
        $viewer = $this->member($company, ['attendance.view']);

        $memberTools = collect(ToolCatalog::forUser($member))->pluck('name');
        $this->assertNotContains('attendance_today', $memberTools);
        $this->assertNotContains('attendance_corrections', $memberTools);
        $this->assertNotContains('attendance_timesheets', $memberTools);

        $viewerTools = collect(ToolCatalog::forUser($viewer))->pluck('name');
        $this->assertContains('attendance_today', $viewerTools);
        $this->assertContains('attendance_daily_log', $viewerTools);
        $this->assertContains('attendance_event_log', $viewerTools);
        // Dedicated read grants gate their own queues — plain view is not enough.
        $this->assertNotContains('attendance_corrections', $viewerTools);
        $this->assertNotContains('attendance_exceptions', $viewerTools);
        $this->assertNotContains('attendance_timesheets', $viewerTools);

        $denied = ToolCatalog::execute('attendance_today', [], $member);
        $this->assertArrayHasKey('error', $denied);
    }

    // =====================================================================
    // review_attendance_correction
    // =====================================================================

    private function correction(Employee $emp, array $over = []): AttendanceCorrection
    {
        return AttendanceCorrection::create(array_merge([
            'employee_id' => $emp->id, 'correction_type' => 'MISSING_PUNCH',
            'target_date' => '2026-01-10', 'requested_event_type' => 'CLOCK_OUT',
            'requested_time' => '2026-01-10 17:30:00', 'reason' => 'Forgot to clock out',
            'status' => 'PENDING',
        ], $over));
    }

    public function test_review_correction_approve_and_reject(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u, 'Alice');
        $correction = $this->correction($emp);

        // Preview — English ask, disclosed effects, no raw codes.
        $prev = ToolCatalog::execute('review_attendance_correction', [
            'employee' => 'Alice', 'decision' => 'approve',
        ], $actor);
        $this->assertTrue($prev['data']['awaiting_confirmation'] ?? false, json_encode($prev));
        $this->assertStringContainsString('missing punch', $prev['summary']);
        $this->assertStringContainsString('clock-out', $prev['summary']);
        $this->assertStringContainsString('stamps the punch', $prev['summary']);
        $this->assertStringContainsString('recalculates', $prev['summary']);
        $this->assertStringNotContainsString('MISSING_PUNCH', json_encode($prev));
        $this->assertStringNotContainsString('CLOCK_OUT', json_encode($prev));

        $done = ToolCatalog::execute('review_attendance_correction', [
            'employee' => 'Alice', 'decision' => 'approve',
            'confirm_token' => $prev['data']['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('Approved', $done['summary']);
        $this->assertEquals('APPROVED', $correction->fresh()->status);
        // The real controller stamped a manual punch for the approved ask.
        $this->assertDatabaseHas('attendance_events', [
            'employee_id' => $emp->id, 'event_type' => 'CLOCK_OUT', 'source' => 'MANUAL',
        ]);

        // Second pending correction → reject with reason.
        $c2 = $this->correction($emp, ['target_date' => '2026-01-11', 'requested_time' => '2026-01-11 17:30:00']);
        $prev2 = ToolCatalog::execute('review_attendance_correction', [
            'employee' => 'Alice', 'decision' => 'reject', 'reason' => 'You were off that day',
        ], $actor);
        $done2 = ToolCatalog::execute('review_attendance_correction', [
            'employee' => 'Alice', 'decision' => 'reject', 'reason' => 'You were off that day',
            'confirm_token' => $prev2['data']['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('Rejected', $done2['summary']);
        $fresh = $c2->fresh();
        $this->assertEquals('REJECTED', $fresh->status);
        $this->assertEquals('You were off that day', $fresh->rejection_reason);
    }

    public function test_review_correction_sod_and_guards(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company, ['attendance.correction.approve']);
        $emp = $this->employee($u, 'Alice'); // linked to user $u
        $this->correction($emp);

        // SoD — the subject's own account can never decide it.
        $own = ToolCatalog::execute('review_attendance_correction', [
            'employee' => 'Alice', 'decision' => 'approve',
        ], $u);
        $this->assertStringContainsString('your own attendance', $own['summary']);
        $this->assertEquals('PENDING', AttendanceCorrection::first()->status);

        // Reject without a reason is refused before any preview.
        $noReason = ToolCatalog::execute('review_attendance_correction', [
            'employee' => 'Alice', 'decision' => 'reject',
        ], $actor);
        $this->assertStringContainsString('needs a reason', $noReason['summary']);

        // Two pending → asks which date instead of guessing.
        $this->correction($emp, ['target_date' => '2026-01-12', 'requested_time' => '2026-01-12 17:30:00']);
        $many = ToolCatalog::execute('review_attendance_correction', [
            'employee' => 'Alice', 'decision' => 'approve',
        ], $actor);
        $this->assertStringContainsString('give me the date', $many['summary']);
        $this->assertStringContainsString('2026-01-10', $many['summary']);

        // Date disambiguates.
        $one = ToolCatalog::execute('review_attendance_correction', [
            'employee' => 'Alice', 'decision' => 'approve', 'date' => '2026-01-12',
        ], $actor);
        $this->assertTrue($one['data']['awaiting_confirmation'] ?? false, json_encode($one));

        // Permission gate — plain member never sees it.
        $plain = $this->member($company);
        $this->assertNotContains('review_attendance_correction', collect(ToolCatalog::forUser($plain))->pluck('name'));
        $this->assertContains('review_attendance_correction', collect(ToolCatalog::forUser($u))->pluck('name'));
        $denied = ToolCatalog::execute('review_attendance_correction', [
            'employee' => 'Alice', 'decision' => 'approve',
        ], $plain);
        $this->assertArrayHasKey('error', $denied);
    }
}
