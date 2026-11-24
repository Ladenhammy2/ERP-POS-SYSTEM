<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\LeaveBalance;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantLeaveAdminToolsTest extends TestCase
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

    private function type(array $over = []): LeaveType
    {
        return LeaveType::create(array_merge([
            'name' => 'Annual leave', 'code' => 'AL' . rand(10, 99),
            'default_days' => 21, 'is_paid' => true, 'is_carry_forward' => true,
            'status' => 'active',
        ], $over));
    }

    private function balance(Employee $emp, LeaveType $type, int $year, array $over = []): LeaveBalance
    {
        // Employee/leave-type creation observers auto-allocate the
        // current-year row — updateOrCreate keeps fixtures honest.
        return LeaveBalance::updateOrCreate(
            ['employee_id' => $emp->id, 'leave_type_id' => $type->id, 'year' => $year],
            array_merge(['allocated_days' => 21, 'used_days' => 4, 'carried_forward_days' => 2], $over)
        );
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $first = ToolCatalog::execute($tool, $args, $actor);
        $this->assertTrue($first['data']['awaiting_confirmation'] ?? false, "expected a preview, got: " . json_encode($first));
        $this->assertArrayHasKey('confirm_token', $first['data']);
        return [$first, ToolCatalog::execute($tool, $args + ['confirm_token' => $first['data']['confirm_token']], $actor)];
    }

    // =====================================================================

    public function test_create_update_delete_leave_type(): void
    {
        [$actor, $company] = $this->context();

        [$prev, $done] = $this->confirm('create_leave_type', [
            'name' => 'Annual leave', 'code' => 'AL',
            'default_days' => 21, 'paid' => true, 'carry_forward' => true,
        ], $actor);
        $this->assertStringContainsString('21 days a year', $prev['summary']);
        $this->assertStringContainsString('paid', $prev['summary']);
        $this->assertStringContainsString('carry forward', $prev['summary']);
        $this->assertStringContainsString('immediately gives every active employee', $prev['summary']); // observer side effect disclosed
        $this->assertStringNotContainsString('is_paid', json_encode($prev));
        $this->assertStringNotContainsString('default_days', json_encode($prev));
        $this->assertStringContainsString('created', $done['summary']);
        $type = LeaveType::where('code', 'AL')->firstOrFail();

        [$uprev, $udone] = $this->confirm('update_leave_type', [
            'leave_type' => 'Annual leave', 'default_days' => 25, 'paid' => false,
        ], $actor);
        $this->assertStringContainsString('unpaid', $uprev['summary']);
        $this->assertStringContainsString('re-sync', $uprev['summary']); // honesty about payslip impact
        $this->assertStringContainsString('updated', $udone['summary']);
        $this->assertEquals(25.0, (float) $type->fresh()->default_days);
        $this->assertFalse((bool) $type->fresh()->is_paid);

        [$dprev, $ddone] = $this->confirm('delete_leave_type', ['leave_type' => 'Annual leave'], $actor);
        $this->assertStringContainsString('deleted', $ddone['summary']);
        $this->assertNull(LeaveType::where('code', 'AL')->first());
    }

    public function test_delete_refused_when_requests_exist(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u);
        $type = $this->type();
        LeaveRequest::create([
            'employee_id' => $emp->id, 'leave_type_id' => $type->id,
            'start_date' => '2026-03-01', 'end_date' => '2026-03-02',
            'total_days' => 2, 'status' => 'pending',
        ]);

        [$prev, $done] = $this->confirm('delete_leave_type', ['leave_type' => $type->code], $actor);
        $this->assertStringContainsString('will be refused', $prev['summary']);
        // Confirmed → real controller refuses (mapped to English by callPurchaseEndpoint).
        $this->assertStringContainsStringIgnoringCase('request', json_encode($done));
        $this->assertNotNull($type->fresh());
    }

    public function test_leave_type_detail_uses_plain_words(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u, 'Alice');
        $type = $this->type(['code' => 'AL']);
        $this->balance($emp, $type, (int) now()->year);

        $res = ToolCatalog::execute('get_leave_type', ['leave_type' => 'AL'], $actor);
        $out = json_encode($res);
        $this->assertStringContainsString('21 days a year', $out);
        $this->assertStringContainsString('paid leave', $out);
        $this->assertStringContainsString('carry into next year', $out);
        $this->assertStringContainsString('Alice Test', $out);
        foreach (['is_paid', 'is_carry_forward', 'default_days', 'leave_balances', 'leave_requests'] as $banned) {
            $this->assertStringNotContainsString($banned, $out, "leaked {$banned}");
        }
    }

    public function test_allocate_update_remove_balance(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u, 'Alice');
        $type = $this->type(['code' => 'AL']);
        // Creating the type auto-allocated Alice a CURRENT-year balance —
        // allocate next year's to exercise the write path.
        $year = (int) now()->year + 1;

        [$prev, $done] = $this->confirm('allocate_leave_balance', [
            'employee' => 'Alice', 'leave_type' => 'AL', 'year' => $year,
        ], $actor);
        $this->assertStringContainsString('21-day yearly entitlement', $prev['summary']); // defaults to type's days
        $this->assertStringContainsString('carried-forward', $prev['summary']);
        $this->assertStringContainsString('balance', $done['summary']);
        $bal = LeaveBalance::where('employee_id', $emp->id)->where('year', $year)->firstOrFail();
        $this->assertEquals(21.0, (float) $bal->allocated_days);

        // Duplicate allocate is told to use update instead.
        $dup = ToolCatalog::execute('allocate_leave_balance', [
            'employee' => 'Alice', 'leave_type' => 'AL', 'year' => $year,
        ], $actor);
        $this->assertStringContainsString('already has', $dup['summary']);

        [$uprev, $udone] = $this->confirm('update_leave_balance', [
            'employee' => 'Alice', 'leave_type' => 'AL', 'year' => $year, 'allocated_days' => 30,
        ], $actor);
        $this->assertStringContainsString('allocated days', $uprev['summary']);
        $this->assertEquals(30.0, (float) $bal->fresh()->allocated_days);

        [, $ddone] = $this->confirm('remove_leave_balance', [
            'employee' => 'Alice', 'leave_type' => 'AL', 'year' => $year,
        ], $actor);
        $this->assertStringContainsString('Removed', $ddone['summary']);
        $this->assertNull($bal->fresh());
    }

    public function test_remove_refused_while_live_requests_rely_on_it(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u, 'Alice');
        $type = $this->type(['code' => 'AL']);
        $year = (int) now()->year;
        $this->balance($emp, $type, $year);
        LeaveRequest::create([
            'employee_id' => $emp->id, 'leave_type_id' => $type->id,
            'start_date' => "{$year}-06-01", 'end_date' => "{$year}-06-02",
            'total_days' => 2, 'status' => 'approved',
        ]);

        [$prev, $done] = $this->confirm('remove_leave_balance', [
            'employee' => 'Alice', 'leave_type' => 'AL', 'year' => $year,
        ], $actor);
        $this->assertStringContainsString('will be refused', $prev['summary']);
        $this->assertNotNull(LeaveBalance::where('employee_id', $emp->id)->first());
    }

    public function test_balance_grid_and_bulk_allocate(): void
    {
        [$actor, $company] = $this->context();
        $u1 = $this->member($company);
        $u2 = $this->member($company);
        $e1 = $this->employee($u1, 'Alice');
        $e2 = $this->employee($u2, 'Bob');
        $type = $this->type(['code' => 'AL']);
        $year = (int) now()->year;
        $this->balance($e1, $type, $year);

        $res = ToolCatalog::execute('leave_balance_list', ['employee' => 'Alice'], $actor);
        $out = json_encode($res);
        $this->assertStringContainsString('1 leave balance', $res['summary']);
        $this->assertStringContainsString('Alice Test', $out);
        foreach (['allocated_days', 'carried_forward_days', 'employee_id', 'leave_type_id'] as $banned) {
            $this->assertStringNotContainsString($banned, $out, "leaked {$banned}");
        }

        [$prev, $done] = $this->confirm('bulk_allocate_leave', ['year' => $year + 1], $actor);
        $this->assertStringContainsString('every active employee', $prev['summary']);
        $this->assertStringContainsString('skipped', $prev['summary']);
        $this->assertStringContainsString('created', $done['summary']);
        // Both employees got a next-year balance on the active type.
        $this->assertNotNull(LeaveBalance::where('employee_id', $e2->id)->where('year', $year + 1)->first());
        // Re-running skips existing rows.
        [, $again] = $this->confirm('bulk_allocate_leave', ['year' => $year + 1], $actor);
        $this->assertStringContainsString('0 balance(s) created', $again['summary']);
    }

    public function test_english_only_and_permission_gates(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company);
        $viewer = $this->member($company, ['leave.view']);
        $assigner = $this->member($company, ['leave.assign']);
        $this->type(['code' => 'AL']);

        $memberTools = collect(ToolCatalog::forUser($member))->pluck('name');
        foreach (['get_leave_type', 'leave_balance_list', 'create_leave_type', 'update_leave_type', 'delete_leave_type', 'allocate_leave_balance', 'update_leave_balance', 'remove_leave_balance', 'bulk_allocate_leave'] as $t) {
            $this->assertNotContains($t, $memberTools, "{$t} leaked to member");
        }

        $viewerTools = collect(ToolCatalog::forUser($viewer))->pluck('name');
        $this->assertContains('get_leave_type', $viewerTools);
        $this->assertContains('leave_balance_list', $viewerTools);
        $this->assertNotContains('create_leave_type', $viewerTools);
        $this->assertNotContains('allocate_leave_balance', $viewerTools);

        $assignerTools = collect(ToolCatalog::forUser($assigner))->pluck('name');
        $this->assertContains('allocate_leave_balance', $assignerTools);
        $this->assertContains('bulk_allocate_leave', $assignerTools);
        $this->assertNotContains('create_leave_type', $assignerTools); // needs leave.create
        $this->assertNotContains('delete_leave_type', $assignerTools); // needs leave.delete

        // Direct execution is fail-closed too.
        $denied = ToolCatalog::execute('create_leave_type', ['name' => 'X', 'code' => 'X'], $member);
        $this->assertArrayHasKey('error', $denied);
    }
}
