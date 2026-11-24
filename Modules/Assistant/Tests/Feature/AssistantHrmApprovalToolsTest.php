<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\HRMbot\AdvanceSalaryRequest;
use App\Models\HRMbot\AttendanceException;
use App\Models\HRMbot\AttendanceTimesheet;
use App\Models\HRMbot\DocumentType;
use App\Models\HRMbot\DocumentVersion;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeDocument;
use App\Models\HRMbot\LeaveBalance;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

/**
 * The HRM approver workflows — every decision previews first, replays the
 * page controller (SoD, lifecycle, audit intact), and needs its route's
 * permission. Fail-closed: no permission, no tool.
 */
class AssistantHrmApprovalToolsTest extends TestCase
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

    private function pendingLeave(Employee $emp, LeaveType $type, ?string $start = null): LeaveRequest
    {
        $start = $start ?? now()->addDays(10)->toDateString();
        return LeaveRequest::create([
            'employee_id' => $emp->id,
            'leave_type_id' => $type->id,
            'start_date' => $start,
            'end_date' => now()->parse($start)->addDays(1)->toDateString(),
            'total_days' => 2,
            'day_part' => 'full',
            'reason' => 'personal',
            'status' => 'pending',
        ]);
    }

    private function balance(Employee $emp, LeaveType $type, int $year): LeaveBalance
    {
        // Employee creation auto-allocates for active types — updateOrCreate so
        // the fixture never collides with that row.
        return LeaveBalance::updateOrCreate(
            ['employee_id' => $emp->id, 'leave_type_id' => $type->id, 'year' => $year],
            ['allocated_days' => 21, 'used_days' => 0, 'carried_forward_days' => 0]
        );
    }

    private function pendingAdvance(Employee $emp): AdvanceSalaryRequest
    {
        return AdvanceSalaryRequest::create([
            'employee_id' => $emp->id,
            'amount' => 500, 'currency_code' => 'USD',
            'reason' => 'Emergency', 'requested_month' => now()->addMonth()->format('Y-m'),
            'installments' => 2, 'status' => 'pending',
        ]);
    }

    private function pendingDoc(Employee $emp, User $uploader): EmployeeDocument
    {
        $type = DocumentType::firstOrCreate(
            ['name' => 'National ID', 'company_id' => $emp->company_id],
            ['is_active' => true]
        );
        $doc = EmployeeDocument::create([
            'employee_id' => $emp->id,
            'document_type_id' => $type->id,
            'status' => 'pending_review',
            'company_id' => $emp->company_id,
        ]);
        $version = DocumentVersion::create([
            'employee_document_id' => $doc->id,
            'version_number' => 1,
            'original_filename' => 'id-scan.pdf',
            'storage_key' => 'docs/' . $doc->id . '/v1.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
            'file_hash' => hash('sha256', 'test'),
            'uploaded_by' => $uploader->id,
            'status' => 'pending_review',
        ]);
        $doc->update(['current_version_id' => $version->id]);
        return $doc->fresh();
    }

    private function openException(Employee $emp): AttendanceException
    {
        return AttendanceException::create([
            'employee_id' => $emp->id,
            'exception_type' => 'MISSING_PUNCH',
            'exception_date' => now()->toDateString(),
            'severity' => 'MEDIUM',
            'status' => 'OPEN',
            'company_id' => $emp->company_id,
        ]);
    }

    // ---------------------------------------------------------------

    public function test_tools_are_hidden_without_their_permissions(): void
    {
        [$actor, $company] = $this->context();
        $nobody = $this->member($company);
        $names = collect(ToolCatalog::forUser($nobody))->pluck('name')->all();
        foreach ([
            'pending_leave_approvals' => true,
            'review_leave_request' => true,
            'review_advance_request' => true,
            'pending_document_reviews' => true,
            'review_employee_document' => true,
            'resolve_attendance_exception' => true,
            'generate_timesheets' => true,
            'timesheet_lock' => true,
            'document_audit_log' => true,
            'get_hrm_approvals_guide' => false, // free for everyone
        ] as $tool => $gated) {
            $this->assertSame(! $gated, in_array($tool, $names, true), "{$tool} visibility wrong");
        }
        // execute() fails closed too, not just hides.
        foreach (['review_leave_request', 'review_advance_request', 'review_employee_document',
                  'resolve_attendance_exception', 'generate_timesheets', 'timesheet_lock',
                  'pending_document_reviews', 'document_audit_log'] as $tool) {
            $out = ToolCatalog::execute($tool, [], $nobody);
            $this->assertStringContainsString('permission', strtolower($out['error'] ?? $out['summary'] ?? ''), "{$tool} did not refuse");
        }
        $this->assertStringContainsString('HRM APPROVAL', ToolCatalog::execute('get_hrm_approvals_guide', [], $nobody)['summary']);
    }

    public function test_leave_review_approve_preview_confirm_and_sod(): void
    {
        [$actor, $company] = $this->context();
        $type = $this->type();
        $owner = $this->member($company);
        $emp = $this->employee($company, $owner, 'Lea');
        $req = $this->pendingLeave($emp, $type);
        $this->balance($emp, $type, now()->addDays(10)->year);

        $approver = $this->member($company, ['leave.approve']);
        $this->actingAs($approver); // Auth == executor, as in production

        $queue = ToolCatalog::execute('pending_leave_approvals', [], $approver);
        $this->assertStringContainsString((string) $req->id, json_encode($queue));

        $prev = ToolCatalog::execute('review_leave_request', [
            'decision' => 'approve', 'request' => (string) $req->id,
        ], $approver);
        $this->assertArrayHasKey('confirm_token', $prev['data'] ?? []);
        $this->assertSame('pending', $req->fresh()->status);

        $done = ToolCatalog::execute('review_leave_request', [
            'decision' => 'approve', 'request' => (string) $req->id,
            'confirm_token' => $prev['data']['confirm_token'],
        ], $approver);
        $this->assertSame('approved', $req->fresh()->status, $done['summary'] ?? '');
        $this->assertSame(2.0, (float) LeaveBalance::where('employee_id', $emp->id)->first()->used_days);

        $again = ToolCatalog::execute('review_leave_request', [
            'decision' => 'reject', 'request' => (string) $req->id, 'reason' => 'late',
        ], $approver);
        $this->assertStringContainsString('not pending', $again['summary']);
    }

    public function test_leave_review_reject_needs_reason_and_requester_cannot_decide_own(): void
    {
        [$actor, $company] = $this->context();
        $type = $this->type();
        $owner = $this->member($company, ['leave.approve']); // holds the perm AND owns the request
        $emp = $this->employee($company, $owner, 'Self');
        $req = $this->pendingLeave($emp, $type);
        $this->balance($emp, $type, now()->addDays(10)->year);

        $this->actingAs($owner);
        $out = ToolCatalog::execute('review_leave_request', [
            'decision' => 'reject', 'request' => (string) $req->id,
        ], $owner);
        $this->assertStringContainsString('reason', $out['summary']);

        $out = ToolCatalog::execute('review_leave_request', [
            'decision' => 'approve', 'request' => (string) $req->id,
        ], $owner);
        $this->assertStringContainsString('own leave request', $out['summary']);
        $this->assertSame('pending', $req->fresh()->status);

        $approver = $this->member($company, ['leave.approve']);
        $this->actingAs($approver);
        $prev = ToolCatalog::execute('review_leave_request', [
            'decision' => 'reject', 'request' => (string) $req->id, 'reason' => 'No cover available',
        ], $approver);
        $done = ToolCatalog::execute('review_leave_request', [
            'decision' => 'reject', 'request' => (string) $req->id, 'reason' => 'No cover available',
            'confirm_token' => $prev['data']['confirm_token'],
        ], $approver);
        $this->assertSame('rejected', $req->fresh()->status, $done['summary'] ?? '');
        $this->assertSame('No cover available', $req->fresh()->rejection_reason);
        $this->assertSame(0.0, (float) LeaveBalance::where('employee_id', $emp->id)->first()->used_days);
    }

    public function test_leave_approval_without_balance_relays_controller_refusal(): void
    {
        [$actor, $company] = $this->context();
        $type = $this->type();
        $emp = $this->employee($company, null, 'NoBal');
        // A request for a year with no allocated balance — employee creation
        // auto-allocated only this year's.
        $req = $this->pendingLeave($emp, $type, now()->addYears(2)->toDateString());
        LeaveBalance::where('employee_id', $emp->id)
            ->where('leave_type_id', $type->id)
            ->where('year', now()->addYears(2)->year)
            ->delete();

        $approver = $this->member($company, ['leave.approve']);
        $this->actingAs($approver);
        $prev = ToolCatalog::execute('review_leave_request', [
            'decision' => 'approve', 'request' => (string) $req->id,
        ], $approver);
        $done = ToolCatalog::execute('review_leave_request', [
            'decision' => 'approve', 'request' => (string) $req->id,
            'confirm_token' => $prev['data']['confirm_token'],
        ], $approver);
        $this->assertStringContainsString('balance', strtolower($done['summary']));
        $this->assertSame('pending', $req->fresh()->status);
    }

    public function test_advance_review_reject_and_stall_and_sod(): void
    {
        [$actor, $company] = $this->context();
        $owner = $this->member($company, ['advance_salary.approve']);
        $emp = $this->employee($company, $owner, 'Adv');
        $req = $this->pendingAdvance($emp);

        $this->actingAs($owner);
        $out = ToolCatalog::execute('review_advance_request', [
            'decision' => 'approve', 'request' => (string) $req->id,
        ], $owner);
        $this->assertStringContainsString('own advance', $out['summary']);

        $approver = $this->member($company, ['advance_salary.approve']);
        $this->actingAs($approver);

        $out = ToolCatalog::execute('review_advance_request', [
            'decision' => 'reject', 'request' => (string) $req->id,
        ], $approver);
        $this->assertStringContainsString('remarks', $out['summary']);

        $prev = ToolCatalog::execute('review_advance_request', [
            'decision' => 'stall', 'request' => (string) $req->id, 'remarks' => 'Pending budget review',
        ], $approver);
        $this->assertArrayHasKey('confirm_token', $prev['data'] ?? []);
        $this->assertSame('pending', $req->fresh()->status);
        $done = ToolCatalog::execute('review_advance_request', [
            'decision' => 'stall', 'request' => (string) $req->id, 'remarks' => 'Pending budget review',
            'confirm_token' => $prev['data']['confirm_token'],
        ], $approver);
        $this->assertSame('stalled', $req->fresh()->status, $done['summary'] ?? '');

        $prev = ToolCatalog::execute('review_advance_request', [
            'decision' => 'reject', 'request' => (string) $req->id, 'remarks' => 'Not approved this cycle',
        ], $approver);
        $done = ToolCatalog::execute('review_advance_request', [
            'decision' => 'reject', 'request' => (string) $req->id, 'remarks' => 'Not approved this cycle',
            'confirm_token' => $prev['data']['confirm_token'],
        ], $approver);
        $this->assertSame('rejected', $req->fresh()->status, $done['summary'] ?? '');

        $out = ToolCatalog::execute('review_advance_request', [
            'decision' => 'approve', 'request' => (string) $req->id,
        ], $approver);
        $this->assertStringContainsString('pending or stalled', $out['summary']);
    }

    public function test_document_review_per_decision_permission_and_sod(): void
    {
        [$actor, $company] = $this->context();
        $uploaderUser = $this->member($company);
        $emp = $this->employee($company, $uploaderUser, 'Doc');
        $doc = $this->pendingDoc($emp, $uploaderUser);

        $approverPerm = $this->member($company, ['document.approve']);
        $rejectPerm = $this->member($company, ['document.reject']);

        // document.reject holder cannot approve.
        $this->actingAs($rejectPerm);
        $out = ToolCatalog::execute('review_employee_document', [
            'decision' => 'approve', 'document' => (string) $doc->id,
        ], $rejectPerm);
        $this->assertStringContainsString('document.approve', $out['summary']);

        // document.approve holder cannot reject.
        $this->actingAs($approverPerm);
        $out = ToolCatalog::execute('review_employee_document', [
            'decision' => 'reject', 'document' => (string) $doc->id, 'reason' => 'Blurry scan',
        ], $approverPerm);
        $this->assertStringContainsString('document.reject', $out['summary']);

        // Reject needs a reason.
        $this->actingAs($rejectPerm);
        $out = ToolCatalog::execute('review_employee_document', [
            'decision' => 'reject', 'document' => (string) $doc->id,
        ], $rejectPerm);
        $this->assertStringContainsString('reason', $out['summary']);

        // SoD — the uploader can never review their own file (controller side).
        $uploaderWithPerm = $this->member($company, ['document.approve']);
        $emp->update(['user_id' => $uploaderWithPerm->id]);
        $doc->currentVersion?->update(['uploaded_by' => $uploaderWithPerm->id]);
        $this->actingAs($uploaderWithPerm);
        $prev = ToolCatalog::execute('review_employee_document', [
            'decision' => 'approve', 'document' => (string) $doc->id,
        ], $uploaderWithPerm);
        $done = ToolCatalog::execute('review_employee_document', [
            'decision' => 'approve', 'document' => (string) $doc->id,
            'confirm_token' => $prev['data']['confirm_token'],
        ], $uploaderWithPerm);
        $this->assertStringContainsString('uploaded yourself', $done['summary']);
        $this->assertSame('pending_review', $doc->fresh()->status);
        $doc->currentVersion?->update(['uploaded_by' => $uploaderUser->id]);

        // Approve previews then confirms.
        $this->actingAs($approverPerm);
        $prev = ToolCatalog::execute('review_employee_document', [
            'decision' => 'approve', 'document' => (string) $doc->id,
        ], $approverPerm);
        $this->assertArrayHasKey('confirm_token', $prev['data'] ?? []);
        $this->assertSame('pending_review', $doc->fresh()->status);
        $done = ToolCatalog::execute('review_employee_document', [
            'decision' => 'approve', 'document' => (string) $doc->id,
            'confirm_token' => $prev['data']['confirm_token'],
        ], $approverPerm);
        $this->assertSame('approved', $doc->fresh()->status, $done['summary'] ?? '');

        // The review queue tool reads the library.
        $librarian = $this->member($company, ['document.view']);
        $this->actingAs($librarian);
        $doc2 = $this->pendingDoc($emp, $uploaderUser);
        $queue = ToolCatalog::execute('pending_document_reviews', [], $librarian);
        $this->assertStringContainsString((string) $doc2->id, json_encode($queue));
    }

    public function test_attendance_exception_resolve_and_ignore(): void
    {
        [$actor, $company] = $this->context();
        $emp = $this->employee($company, null, 'Exc');
        $ex = $this->openException($emp);
        $resolver = $this->member($company, ['attendance.exception.resolve']);
        $this->actingAs($resolver);

        $prev = ToolCatalog::execute('resolve_attendance_exception', [
            'action' => 'resolve', 'exception' => (string) $ex->id, 'notes' => 'Correction approved',
        ], $resolver);
        $this->assertArrayHasKey('confirm_token', $prev['data'] ?? []);
        $this->assertSame('OPEN', $ex->fresh()->status);
        $done = ToolCatalog::execute('resolve_attendance_exception', [
            'action' => 'resolve', 'exception' => (string) $ex->id, 'notes' => 'Correction approved',
            'confirm_token' => $prev['data']['confirm_token'],
        ], $resolver);
        $this->assertSame('RESOLVED', $ex->fresh()->status, $done['summary'] ?? '');

        $out = ToolCatalog::execute('resolve_attendance_exception', [
            'action' => 'ignore', 'exception' => (string) $ex->id,
        ], $resolver);
        $this->assertStringContainsString('already', $out['summary']);

        $ex2 = $this->openException($emp);
        $prev = ToolCatalog::execute('resolve_attendance_exception', [
            'action' => 'ignore', 'exception' => (string) $ex2->id,
        ], $resolver);
        $done = ToolCatalog::execute('resolve_attendance_exception', [
            'action' => 'ignore', 'exception' => (string) $ex2->id,
            'confirm_token' => $prev['data']['confirm_token'],
        ], $resolver);
        $this->assertSame('IGNORED', $ex2->fresh()->status, $done['summary'] ?? '');
    }

    public function test_timesheet_generate_and_lock_unlock(): void
    {
        [$actor, $company] = $this->context();
        $emp = $this->employee($company, null, 'Ts');
        $gen = $this->member($company, ['attendance.timesheet.generate']);
        $locker = $this->member($company, ['attendance.timesheet.lock']);

        $this->actingAs($gen);
        $out = ToolCatalog::execute('generate_timesheets', ['from_date' => '2026-01-01'], $gen);
        $this->assertStringContainsString('from_date and to_date', $out['summary']);

        $prev = ToolCatalog::execute('generate_timesheets', [
            'from_date' => '2026-01-01', 'to_date' => '2026-01-31', 'employee' => $emp->employee_number,
        ], $gen);
        $this->assertArrayHasKey('confirm_token', $prev['data'] ?? []);
        $done = ToolCatalog::execute('generate_timesheets', [
            'from_date' => '2026-01-01', 'to_date' => '2026-01-31', 'employee' => $emp->employee_number,
            'confirm_token' => $prev['data']['confirm_token'],
        ], $gen);
        $this->assertNotEmpty($done['summary']);

        $this->actingAs($locker);
        $ts = AttendanceTimesheet::where('employee_id', $emp->id)->first();
        if (! $ts) {
            // No attendance in range → generation legitimately skipped the
            // employee; locking must refuse honestly instead.
            $out = ToolCatalog::execute('timesheet_lock', [
                'action' => 'lock', 'employee' => $emp->employee_number,
            ], $locker);
            $this->assertStringContainsString('No timesheet', $out['summary']);
            return;
        }
        $prev = ToolCatalog::execute('timesheet_lock', [
            'action' => 'lock', 'employee' => $emp->employee_number,
        ], $locker);
        $done = ToolCatalog::execute('timesheet_lock', [
            'action' => 'lock', 'employee' => $emp->employee_number,
            'confirm_token' => $prev['data']['confirm_token'],
        ], $locker);
        $this->assertSame('LOCKED', $ts->fresh()->lock_status, $done['summary'] ?? '');

        $prev = ToolCatalog::execute('timesheet_lock', [
            'action' => 'unlock', 'employee' => $emp->employee_number,
        ], $locker);
        $done = ToolCatalog::execute('timesheet_lock', [
            'action' => 'unlock', 'employee' => $emp->employee_number,
            'confirm_token' => $prev['data']['confirm_token'],
        ], $locker);
        $this->assertSame('OPEN', $ts->fresh()->lock_status, $done['summary'] ?? '');
    }

    public function test_foreign_company_records_are_invisible(): void
    {
        [$actor, $company] = $this->context();
        $type = $this->type();
        $emp = $this->employee($company, null, 'Home');
        $req = $this->pendingLeave($emp, $type);

        // Raw-repoint a request + its employee to a foreign tenant —
        // BelongsToCompany force-stamps session company on model create.
        $foreign = Company::create(['name' => 'Other Co', 'is_active' => true]);
        $fEmp = $this->employee($company, null, 'Foreign');
        $fReq = $this->pendingLeave($fEmp, $type, now()->addDays(5)->toDateString());
        DB::table('employees')->where('id', $fEmp->id)->update(['company_id' => $foreign->id]);
        DB::table('leave_requests')->where('id', $fReq->id)->update(['company_id' => $foreign->id]);

        $approver = $this->member($company, ['leave.approve']);
        $this->actingAs($approver);
        $out = ToolCatalog::execute('review_leave_request', [
            'decision' => 'approve', 'request' => (string) $fReq->id,
        ], $approver);
        $this->assertStringContainsString('No pending leave request', $out['summary']);
        $this->assertSame('pending', DB::table('leave_requests')->find($fReq->id)->status);

        $queue = ToolCatalog::execute('pending_leave_approvals', [], $approver);
        $ids = collect($queue['table']['rows'] ?? [])->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertContains((int) $req->id, $ids);
        $this->assertNotContains((int) $fReq->id, $ids);
    }

    public function test_confirm_token_is_single_use_and_scoped(): void
    {
        [$actor, $company] = $this->context();
        $type = $this->type();
        $emp = $this->employee($company, null, 'Tok');
        $req = $this->pendingLeave($emp, $type);
        $this->balance($emp, $type, now()->addDays(10)->year);

        $approver = $this->member($company, ['leave.approve']);
        $this->actingAs($approver);
        $prev = ToolCatalog::execute('review_leave_request', [
            'decision' => 'approve', 'request' => (string) $req->id,
        ], $approver);
        $token = $prev['data']['confirm_token'];
        ToolCatalog::execute('review_leave_request', [
            'decision' => 'approve', 'request' => (string) $req->id, 'confirm_token' => $token,
        ], $approver);
        $this->assertSame('approved', $req->fresh()->status);

        // Replaying the consumed token on a second request must not execute —
        // it only gets a fresh preview back.
        $req2 = $this->pendingLeave($emp, $type, now()->addDays(20)->toDateString());
        ToolCatalog::execute('review_leave_request', [
            'decision' => 'approve', 'request' => (string) $req2->id, 'confirm_token' => $token,
        ], $approver);
        $this->assertSame('pending', $req2->fresh()->status);
    }

    public function test_responses_are_plain_english_no_backend_codes(): void
    {
        [$actor, $company] = $this->context();
        $uploaderUser = $this->member($company);
        $emp = $this->employee($company, $uploaderUser, 'Doc');
        $this->pendingDoc($emp, $uploaderUser);

        $reviewer = $this->member($company, ['document.view', 'document.approve']);
        $this->actingAs($reviewer);

        $queue = ToolCatalog::execute('pending_document_reviews', [], $reviewer);
        $flat = json_encode($queue);
        $this->assertStringNotContainsString('pending_review', $flat);
        $this->assertStringContainsString('pending review', $flat);

        $compliance = ToolCatalog::execute('document_compliance', [], $reviewer);
        $flat2 = json_encode($compliance);
        $this->assertStringNotContainsString('pending_review', $flat2);
        $this->assertStringNotContainsString('changes_requested', $flat2);
        $this->assertStringNotContainsString('expiring_soon', $flat2);
        $this->assertStringNotContainsString('missing_required', $flat2);
        $this->assertStringContainsString('awaiting review', strtolower($flat2));

        // Decision previews speak words, not codes.
        $type = $this->type();
        $req = $this->pendingLeave($emp, $type);
        $approver = $this->member($company, ['leave.approve']);
        $this->actingAs($approver);
        $prev = ToolCatalog::execute('review_leave_request', [
            'decision' => 'reject', 'request' => (string) $req->id, 'reason' => 'No cover',
        ], $approver);
        // Statuses/verbs render as words — only the confirm_token arg name may
        // carry an underscore, never a backend code.
        $summary = (string) ($prev['summary'] ?? '');
        $this->assertStringNotContainsString('pending', strtolower(explode('Show this', $summary)[0]));
        preg_match_all('/\b[a-z]+_[a-z_]+\b/', $summary, $codes);
        $this->assertSame(['confirm_token'], array_values(array_unique($codes[0])));
    }
}
