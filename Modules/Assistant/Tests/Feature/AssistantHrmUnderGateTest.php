<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\HRMbot\DocumentType;
use App\Models\HRMbot\Employee;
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

/**
 * Regression for the HRM audit under-gates: the assistant must never grant
 * more than the page. cancel_leave_request (others) needs leave.approve/
 * leave.manage; filing leave on-behalf needs leave.request; leave_report
 * needs reports.leave; document_types' inactive/config view needs
 * document_type.manage.
 */
class AssistantHrmUnderGateTest extends TestCase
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

    private function employee(Company $company, ?User $user = null, string $first = 'Emp'): Employee
    {
        return Employee::create([
            'employee_number' => 'E' . rand(10000, 99999),
            'first_name' => $first, 'last_name' => 'Test',
            'email' => strtolower($first) . rand(1000, 9999) . '@test.local',
            'job_title' => 'Tester', 'salary_1' => 0, 'currency_1' => 'USD',
            'company_id' => $company->id,
            'user_id' => $user?->id,
            'status' => 'active',
        ]);
    }

    private function type(): LeaveType
    {
        return LeaveType::create([
            'name' => 'Annual leave', 'code' => 'AL' . rand(10, 99),
            'default_days' => 21, 'is_paid' => true, 'status' => 'active',
        ]);
    }

    private function pendingRequest(Employee $emp, LeaveType $type): LeaveRequest
    {
        return LeaveRequest::create([
            'employee_id' => $emp->id,
            'leave_type_id' => $type->id,
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(11)->toDateString(),
            'total_days' => 2,
            'day_part' => 'full',
            'reason' => 'personal',
            'status' => 'pending',
        ]);
    }

    // ---------------------------------------------------------------

    public function test_leave_view_holder_cannot_delete_another_employees_pending_request(): void
    {
        [$actor, $company] = $this->context();
        $type = $this->type();

        $owner = $this->member($company);
        $ownerEmp = $this->employee($company, $owner, 'Owner');
        $req = $this->pendingRequest($ownerEmp, $type);

        // A leave.view staff member: read-only on the page — must NOT delete it.
        $viewer = $this->member($company, ['leave.view']);
        $out = ToolCatalog::execute('cancel_leave_request', ['request' => (string) $req->id], $viewer);
        $this->assertStringContainsString("don't have permission", $out['summary']);
        $this->assertNull($req->fresh()->deleted_at ?? null);
        $this->assertSame('pending', LeaveRequest::find($req->id)?->status);

        // The owner may cancel their OWN pending request — preview then confirm.
        $first = ToolCatalog::execute('cancel_leave_request', ['request' => (string) $req->id], $owner);
        $this->assertArrayHasKey('confirm_token', $first['data'] ?? []);
        $done = ToolCatalog::execute('cancel_leave_request', [
            'request' => (string) $req->id,
            'confirm_token' => $first['data']['confirm_token'],
        ], $owner);
        $this->assertStringContainsString('deleted', $done['summary']);
        $this->assertNotNull(LeaveRequest::withTrashed()->find($req->id)?->deleted_at);

        // A leave.approve holder can cancel another employee's pending request.
        $req2 = $this->pendingRequest($ownerEmp, $type);
        $approver = $this->member($company, ['leave.approve']);
        $first = ToolCatalog::execute('cancel_leave_request', ['request' => (string) $req2->id], $approver);
        $done = ToolCatalog::execute('cancel_leave_request', [
            'request' => (string) $req2->id,
            'confirm_token' => $first['data']['confirm_token'],
        ], $approver);
        $this->assertStringContainsString('deleted', $done['summary']);
    }

    public function test_filing_leave_on_behalf_needs_leave_request_not_leave_view(): void
    {
        [$actor, $company] = $this->context();
        $type = $this->type();
        $target = $this->employee($company, null, 'Target');

        $args = [
            'leave_type' => $type->name,
            'start_date' => now()->addDays(20)->toDateString(),
            'end_date' => now()->addDays(21)->toDateString(),
            'employee' => $target->employee_number,
        ];

        // leave.view alone: the page's POST api/leave-requests needs leave.request.
        $viewer = $this->member($company, ['leave.view']);
        $out = ToolCatalog::execute('create_leave_request', $args, $viewer);
        $this->assertStringContainsString("someone else's leave", $out['summary']);
        $this->assertSame(0, LeaveRequest::where('employee_id', $target->id)->count());

        // leave.request holder reaches the preview stage (confirm_token issued).
        $filer = $this->member($company, ['leave.request']);
        $out = ToolCatalog::execute('create_leave_request', $args, $filer);
        $this->assertTrue(
            isset($out['data']['confirm_token']) || str_contains($out['summary'], 'was not submitted') || str_contains($out['summary'], 'Show this summary'),
            'expected preview or validation response, got: ' . json_encode($out)
        );

        // A permission-less employee CAN file for THEMSELVES (self-service, null-gated).
        $self = $this->member($company);
        $this->employee($company, $self, 'Selfy');
        $out = ToolCatalog::execute('create_leave_request', [
            'leave_type' => $type->name,
            'start_date' => now()->addDays(30)->toDateString(),
            'end_date' => now()->addDays(31)->toDateString(),
        ], $self);
        $this->assertTrue(
            isset($out['data']['confirm_token']) || str_contains($out['summary'], 'was not submitted') || str_contains($out['summary'], 'Show this summary'),
            'self filing should reach preview/validation, got: ' . json_encode($out)
        );
    }

    public function test_leave_report_requires_reports_leave(): void
    {
        [$actor, $company] = $this->context();

        $viewer = $this->member($company, ['leave.view']);
        $tools = collect(ToolCatalog::forUser($viewer))->pluck('name');
        $this->assertNotContains('leave_report', $tools);

        $reporter = $this->member($company, ['reports.leave']);
        $tools = collect(ToolCatalog::forUser($reporter))->pluck('name');
        $this->assertContains('leave_report', $tools);
        $out = ToolCatalog::execute('leave_report', ['kind' => 'balance_summary'], $reporter);
        $this->assertArrayNotHasKey('error', $out);
    }

    public function test_document_types_inactive_config_needs_type_manage(): void
    {
        [$actor, $company] = $this->context();

        DocumentType::create(['name' => 'Active Type', 'category' => 'id', 'is_active' => true, 'is_required' => true]);
        DocumentType::create(['name' => 'Retired Type', 'category' => 'id', 'is_active' => false]);

        // document.view holder: the page's api/document-types is document_type.manage —
        // they may see only ACTIVE types (same set the self-service checklist shows).
        $viewer = $this->member($company, ['document.view']);
        $out = ToolCatalog::execute('document_types', [], $viewer);
        $rows = $out['table']['rows'] ?? [];
        $names = array_column($rows, 'name');
        $this->assertContains('Active Type', $names);
        $this->assertNotContains('Retired Type', $names);

        // document_type.manage sees the full config including inactive.
        $manager = $this->member($company, ['document_type.manage']);
        $out = ToolCatalog::execute('document_types', [], $manager);
        $names = array_column($out['table']['rows'] ?? [], 'name');
        $this->assertContains('Retired Type', $names);
    }

    public function test_self_service_tools_are_visible_to_permissionless_employees(): void
    {
        [$actor, $company] = $this->context();
        $plain = $this->member($company);           // zero grants
        $this->employee($company, $plain, 'Plain');

        $tools = collect(ToolCatalog::forUser($plain))->pluck('name');

        // Own-record reads/writes must be reachable — the api/self portal is
        // null-gated, so hiding them would be a capability bug.
        foreach ([
            'my_leave_balances', 'my_leave_requests', 'check_leave_request',
            'create_leave_request', 'cancel_leave_request', 'get_leave_request',
            'my_payslips', 'my_documents', 'my_document_checklist',
            'get_employee_document', 'my_allowances', 'my_deductions',
            'my_advance_requests', 'check_advance_eligibility',
            'create_advance_request', 'cancel_advance_request',
            'create_delivery', 'my_delivery', 'submit_delivery',
            'respond_to_invitation', 'get_calendar_subscription_link',
            'update_event', 'cancel_event', 'get_event', 'list_my_invitations',
            'get_holidays', 'leave_types', 'document_types',
            'my_attendance', 'create_correction', 'my_corrections',
            'my_activity', 'my_activities', 'my_activity_badges',
            'submit_weekly_plan', 'update_weekly_plan', 'withdraw_weekly_plan',
            'get_my_deliveries', 'get_my_delivery_addresses',
            'save_delivery_address', 'get_delivery_policy', 'get_advance_policy',
            'find_meeting_times', 'get_free_busy', 'search_employee_directory',
        ] as $t) {
            $this->assertContains($t, $tools, "self-service tool {$t} is hidden from a permission-less employee");
        }

        // And staff surfaces stay invisible to them.
        foreach (['leave_requests', 'leave_report', 'advance_requests',
                  'archive_document', 'employee_documents', 'payslips_search'] as $t) {
            $this->assertNotContains($t, $tools, "staff tool {$t} leaked into a permission-less user's catalog");
        }

        // Self-scoping: own balances resolve by the linked employee record.
        $type = $this->type();
        $plainEmp = Employee::where('user_id', $plain->id)->first();
        \App\Models\HRMbot\LeaveBalance::updateOrCreate(
            ['employee_id' => $plainEmp->id, 'leave_type_id' => $type->id, 'year' => now()->year],
            ['allocated_days' => 21]
        );
        $out = ToolCatalog::execute('my_leave_balances', [], $plain);
        $this->assertArrayNotHasKey('error', $out);
        $this->assertStringContainsString('leave balances', $out['summary']);
        $this->assertStringContainsString($type->name, json_encode($out['table'] ?? []));
    }
}
