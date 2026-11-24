<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeShiftAssignment;
use App\Models\HRMbot\ShiftDefinition;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantShiftToolsTest extends TestCase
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

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $res = ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? [], 'Confirmation was rejected or errored: ' . json_encode($res));
        return $res;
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

    private function shift(array $over = []): ShiftDefinition
    {
        return ShiftDefinition::create(array_merge([
            'name' => 'Morning',
            'start_time' => '08:00',
            'end_time' => '17:00',
            'grace_minutes' => 10,
            'break_duration_minutes' => 60,
            'is_active' => true,
            'branch_id' => null,
        ], $over));
    }

    // =====================================================================

    public function test_shift_crud_lifecycle(): void
    {
        [$actor, $company] = $this->context();

        // Preview writes nothing.
        $preview = ToolCatalog::execute('create_shift', [
            'name' => 'Night', 'start' => '10pm', 'end' => '6am', 'overnight' => true, 'grace_minutes' => 15,
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertSame(0, ShiftDefinition::count());

        $res = ToolCatalog::execute('create_shift', [
            'name' => 'Night', 'start' => '10pm', 'end' => '6am', 'overnight' => true, 'grace_minutes' => 15,
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $s = ShiftDefinition::firstOrFail();
        $this->assertSame('Night', $s->name);
        $this->assertSame('22:00', substr((string) $s->start_time, 0, 5));
        $this->assertSame('06:00', substr((string) $s->end_time, 0, 5));
        $this->assertTrue((bool) $s->crosses_midnight);
        $this->assertNull($s->branch_id);
        $this->assertStringNotContainsString('crosses_midnight', json_encode($res));

        // Update — rename + deactivate.
        $this->confirm('update_shift', ['shift' => 'Night', 'name' => 'Graveyard', 'active' => false], $actor);
        $s = $s->fresh();
        $this->assertSame('Graveyard', $s->name);
        $this->assertFalse((bool) $s->is_active);

        // Delete — soft delete keeps history.
        $this->confirm('delete_shift', ['shift' => 'Graveyard'], $actor);
        $this->assertSame(0, ShiftDefinition::count());
        $this->assertSame(1, ShiftDefinition::withTrashed()->count());
    }

    public function test_assign_update_and_end(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company);
        $emp = $this->employee($member, 'Alice');
        $morning = $this->shift();
        $night = $this->shift(['name' => 'Night', 'start_time' => '22:00', 'end_time' => '06:00', 'crosses_midnight' => true]);

        // Assign Mon–Fri, exceptions-only recording.
        $res = $this->confirm('assign_shift', [
            'employee' => 'Alice', 'shift' => 'Morning',
            'from' => '2026-01-05', 'days' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'recording' => 'exceptions only',
        ], $actor);
        $a = EmployeeShiftAssignment::firstOrFail();
        $this->assertSame($emp->id, $a->employee_id);
        $this->assertSame($morning->id, $a->shift_definition_id);
        $this->assertSame([1, 2, 3, 4, 5], array_values(array_map('intval', $a->days_of_week)));
        $this->assertSame('NEGATIVE', $a->recording_method);
        $this->assertNull($a->effective_to);

        // Move to nights, open-ended stays, days → every day.
        $this->confirm('update_shift_assignment', [
            'employee' => 'Alice', 'shift' => 'Night', 'days' => ['every day'],
        ], $actor);
        $a = $a->fresh();
        $this->assertSame($night->id, $a->shift_definition_id);
        $this->assertNull($a->days_of_week);

        // End via delete.
        $this->confirm('end_shift_assignment', ['employee' => 'Alice'], $actor);
        $this->assertSame(0, EmployeeShiftAssignment::count());
    }

    public function test_inactive_shift_cannot_be_assigned(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company);
        $this->employee($member, 'Alice');
        $this->shift(['is_active' => false]);

        $res = ToolCatalog::execute('assign_shift', [
            'employee' => 'Alice', 'shift' => 'Morning', 'from' => '2026-01-05',
        ], $actor);
        $this->assertStringContainsStringIgnoringCase('inactive', $res['summary']);
        $this->assertSame(0, EmployeeShiftAssignment::count());
    }

    public function test_assignment_reads_and_employee_shift(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company);
        $emp = $this->employee($member, 'Alice');
        $morning = $this->shift();
        EmployeeShiftAssignment::create([
            'employee_id' => $emp->id, 'shift_definition_id' => $morning->id,
            'effective_from' => now()->subWeek()->toDateString(),
            'days_of_week' => [1, 3, 5], 'recording_method' => 'POSITIVE',
        ]);

        $list = ToolCatalog::execute('shift_assignments', ['employee' => 'Alice'], $actor);
        $this->assertStringContainsString('Morning', json_encode($list));
        $this->assertStringContainsString('records every punch', json_encode($list)); // translated, not POSITIVE
        $this->assertStringNotContainsString('POSITIVE', json_encode($list));

        // Day filter — Monday covered, Sunday not.
        $mon = ToolCatalog::execute('shift_assignments', ['day' => 'monday'], $actor);
        $this->assertStringContainsString('Morning', json_encode($mon));
        $sun = ToolCatalog::execute('shift_assignments', ['day' => 'sunday'], $actor);
        $this->assertStringContainsString('0 shift assignment', $sun['summary']);

        $mine = ToolCatalog::execute('employee_shift', ['employee' => 'Alice'], $actor);
        $this->assertStringContainsStringIgnoringCase('currently on', $mine['summary']);
        $this->assertStringContainsString('Morning', $mine['summary']);
        $this->assertStringNotContainsString('days_of_week', json_encode($mine));
    }

    public function test_shift_reads(): void
    {
        [$actor, $company] = $this->context();
        $this->shift();
        $this->shift(['name' => 'Night', 'is_active' => false]);

        $list = ToolCatalog::execute('shift_definitions', [], $actor);
        $this->assertStringContainsString('Morning', json_encode($list));
        $this->assertStringNotContainsString('crosses_midnight', json_encode($list));
        $this->assertStringNotContainsString('is_active', json_encode($list));

        $active = ToolCatalog::execute('shift_definitions', ['active_only' => true], $actor);
        $this->assertStringContainsString('Morning', json_encode($active));
        $this->assertStringNotContainsString('Night', json_encode($active));

        $get = ToolCatalog::execute('get_shift', ['shift' => 'Morning'], $actor);
        $this->assertStringContainsString('08:00 → 17:00', $get['summary']);
        $this->assertSame(0, count($get['data']['currently_assigned']));

        $pol = ToolCatalog::execute('get_shift_policy', [], $actor);
        $this->assertArrayHasKey('recording', $pol['data']);
        $this->assertStringNotContainsString('POSITIVE', json_encode($pol));
    }

    public function test_permission_gates(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company); // no attendance grants
        $hr = $this->member($company, ['attendance.view']);
        $manager = $this->member($company, ['attendance.shift.manage', 'attendance.assignment.manage']);

        $memberTools = collect(ToolCatalog::forUser($member))->pluck('name');
        $this->assertNotContains('shift_definitions', $memberTools);
        $this->assertNotContains('assign_shift', $memberTools);

        $hrTools = collect(ToolCatalog::forUser($hr))->pluck('name');
        $this->assertContains('shift_definitions', $hrTools);
        $this->assertContains('employee_shift', $hrTools);
        $this->assertNotContains('create_shift', $hrTools); // read grant ≠ manage

        $mgrTools = collect(ToolCatalog::forUser($manager))->pluck('name');
        $this->assertContains('create_shift', $mgrTools);
        $this->assertContains('assign_shift', $mgrTools);

        // Execute-side gate fails closed too.
        $denied = ToolCatalog::execute('create_shift', ['name' => 'X', 'start' => '08:00', 'end' => '17:00'], $hr);
        $this->assertArrayHasKey('error', $denied);
        $denied = ToolCatalog::execute('shift_definitions', [], $member);
        $this->assertArrayHasKey('error', $denied);
    }

    public function test_english_only_output(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company);
        $emp = $this->employee($member, 'Alice');
        $this->shift();
        $this->confirm('assign_shift', ['employee' => 'Alice', 'shift' => 'Morning', 'from' => '2026-01-05'], $actor);

        foreach (['shift_definitions', 'get_shift', 'shift_assignments', 'employee_shift'] as $tool) {
            $args = match ($tool) {
                'get_shift' => ['shift' => 'Morning'],
                'shift_assignments' => ['employee' => 'Alice'],
                'employee_shift' => ['employee' => 'Alice'],
                default => [],
            };
            $out = json_encode(ToolCatalog::execute($tool, $args, $actor));
            foreach (['start_time', 'end_time', 'grace_minutes', 'break_duration', 'crosses_midnight', 'days_of_week', 'recording_method', 'effective_from', 'effective_to', 'is_active', 'POSITIVE', 'NEGATIVE', 'OVERTIME_ONLY', 'shift_definition_id', 'employee_id'] as $banned) {
                $this->assertStringNotContainsString($banned, $out, "{$tool} leaked '{$banned}'");
            }
        }
    }
}
