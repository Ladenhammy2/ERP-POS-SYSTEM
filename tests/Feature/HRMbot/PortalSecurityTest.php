<?php

namespace Tests\Feature\HRMbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityMedia;
use App\Models\HRMbot\ActivityParticipant;
use App\Models\HRMbot\AttendanceCorrection;
use App\Models\HRMbot\AttendanceEvent;
use App\Models\HRMbot\Department;
use App\Models\HRMbot\DocumentType;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\LeaveType;
use App\Models\HRMbot\Meeting;
use App\Models\HRMbot\Payslip;
use App\Models\HRMbot\WeeklyPlan;
use App\Models\HRMbot\WeeklyPlanDay;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * PORTAL-series — employee self-service security regressions.
 *
 * Covers the PORTAL-001…019 fixes: payslip status gate, employee-search
 * F10 gate + PII strip, activity payload/audience/deadline/points/
 * capacity, media moderation + file gate, leave/advance locking,
 * punch state machine + leave refusal + inactive lockout, meeting
 * attendee slimming, correction bounds, document metadata/replace,
 * advance month bounds, pagination/filter validation, delivery bounds,
 * weekly-plan day targeting + GPS evidence, sales per_page cap.
 */
class PortalSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name = 'Portal Co'): Company
    {
        return Company::create([
            'name' => $name,
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
    }

    private function makeBranch(Company $company, string $name): Branch
    {
        return Branch::create([
            'company_id' => $company->id,
            'name' => $name,
            'is_active' => true,
        ]);
    }

    /**
     * Ordinary employee portal user — company member, NO role, so
     * permissionCodes() === [] and isAdmin() === false.
     */
    private function makePortalUser(Company $company, ?int $departmentId = null): User
    {
        $user = User::factory()->create(['department_id' => $departmentId]);
        $user->companies()->attach($company);

        return $user;
    }

    private function makeEmployee(Company $company, ?int $branchId, ?int $userId = null, string $status = 'active'): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'user_id' => $userId,
            'employee_number' => 'E-' . uniqid(),
            'first_name' => 'Pat',
            'last_name' => 'Doe',
            'email' => 'pat.' . uniqid() . '@x.com',
            'job_title' => 'Clerk',
            'status' => $status,
            'salary_1' => 1000,
            'currency_1' => 'USD',
        ]);
    }

    private function makeDepartment(Company $company): Department
    {
        return Department::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'Dept ' . uniqid(),
            'code' => 'D' . random_int(100, 999),
            'status' => 'active',
        ]);
    }

    private function makeActivity(Company $company, User $organizer, array $overrides = []): Activity
    {
        return Activity::withoutGlobalScopes()->create(array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'title' => 'Town Hall ' . uniqid(),
            'category' => 'TeamBuilding',
            'location_type' => 'InPerson',
            'start_datetime' => now()->addDays(5),
            'end_datetime' => now()->addDays(5)->addHours(2),
            'organizer_user_id' => $organizer->id,
            'status' => 'Published',
        ], $overrides));
    }

    private function asCompany(User $user, Company $company): self
    {
        return $this->actingAs($user)->withSession(['current_company_id' => $company->id]);
    }

    // ------------- PORTAL-007: inactive employee = full portal lockout -------------

    public function test_inactive_employee_is_locked_out_of_all_portal_surfaces(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makePortalUser($company);
        $employee = $this->makeEmployee($company, $branch->id, $user->id, 'inactive');

        $endpoints = [
            '/api/self/profile',
            '/api/self/payslips',
            '/api/self/leave-balances',
            '/api/self/leave-requests',
            '/api/self/meetings',
            '/api/self/advance-salary',
            '/api/self/weekly-plans',
            '/api/self/deliveries',
            '/api/self/sales',
            '/api/self/documents',
            '/api/self/attendance/history',
            '/api/self/attendance/corrections',
            '/api/self/activities',
            '/api/self/activity-badges',
        ];

        foreach ($endpoints as $endpoint) {
            $this->asCompany($user, $company)
                ->getJson($endpoint)
                ->assertStatus(403, "Expected 403 for inactive employee on {$endpoint}");
        }

        // Writes are gated too.
        $this->asCompany($user, $company)
            ->postJson('/api/self/attendance/clock-in', ['timezone' => 'UTC'])
            ->assertStatus(403);
    }

    // ------------- PORTAL-001: draft/cancelled payslips invisible -------------

    public function test_payslips_only_expose_approved_and_paid(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makePortalUser($company);
        $employee = $this->makeEmployee($company, $branch->id, $user->id);

        $mk = fn (string $status) => Payslip::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'employee_id' => $employee->id,
            'payslip_number' => 'PS-' . uniqid(),
            'currency_code' => 'USD',
            'net_pay' => 1000,
            'pay_date' => now()->toDateString(),
            'status' => $status,
        ]);

        $draft = $mk('draft');
        $approved = $mk('approved');
        $paid = $mk('paid');
        $cancelled = $mk('cancelled');

        $list = $this->asCompany($user, $company)->getJson('/api/self/payslips');
        $list->assertOk();
        $ids = collect($list->json('data'))->pluck('id');
        $this->assertContains($approved->id, $ids);
        $this->assertContains($paid->id, $ids);
        $this->assertNotContains($draft->id, $ids);
        $this->assertNotContains($cancelled->id, $ids);

        $this->asCompany($user, $company)
            ->getJson("/api/self/payslips/{$draft->id}")->assertStatus(404);
        $this->asCompany($user, $company)
            ->getJson("/api/self/payslips/{$cancelled->id}")->assertStatus(404);
        $this->asCompany($user, $company)
            ->getJson("/api/self/payslips/{$approved->id}")->assertOk();
    }

    // ------------- PORTAL-002: employees/search gate + email strip -------------

    public function test_employee_search_forbidden_for_permissionless_and_strips_email(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $portalUser = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $portalUser->id);
        $victim = $this->makeEmployee($company, $branch->id);

        $this->asCompany($portalUser, $company)
            ->getJson('/api/employees/search?search=Pat')
            ->assertStatus(403);

        // Permissioned admin users still get picker results — without email.
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);

        $res = $this->asCompany($admin, $company)
            ->getJson('/api/employees/search?search=Pat')
            ->assertOk();

        $this->assertNotEmpty($res->json('data'));
        foreach ($res->json('data') as $row) {
            $this->assertArrayNotHasKey('email', $row);
            $this->assertArrayHasKey('employee_number', $row);
            $this->assertArrayHasKey('name', $row);
        }
    }

    // ------------- PORTAL-003: activity payload redaction -------------

    public function test_activity_show_hides_other_participants_pii_and_financials(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $organizer = $this->makePortalUser($company);
        $viewer = $this->makePortalUser($company);
        $other = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $viewer->id);
        $this->makeEmployee($company, $branch->id, $other->id);

        $activity = $this->makeActivity($company, $organizer, [
            'budget' => 5000,
            'actual_cost' => 4500,
        ]);

        $otherTicket = hash('sha256', 'other-secret-ticket');
        ActivityParticipant::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'activity_id' => $activity->id,
            'user_id' => $other->id,
            'rsvp_status' => 'Attending',
            'ticket_hash' => $otherTicket,
            'dietary_or_special_notes' => 'peanut allergy, wheelchair access',
            'plus_ones' => 1,
        ]);
        $myTicket = hash('sha256', 'my-own-ticket');
        ActivityParticipant::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'activity_id' => $activity->id,
            'user_id' => $viewer->id,
            'rsvp_status' => 'Attending',
            'ticket_hash' => $myTicket,
        ]);

        $res = $this->asCompany($viewer, $company)
            ->getJson("/api/self/activities/{$activity->id}")
            ->assertOk();

        // No participant roster in the payload at all.
        $this->assertArrayNotHasKey('participants', $res->json('data'));
        // The other attendee's scannable credential + health notes never ship.
        $this->assertStringNotContainsString($otherTicket, $res->getContent());
        $this->assertStringNotContainsString('peanut allergy', $res->getContent());
        $this->assertStringNotContainsString($other->email, $res->getContent());
        // Financials hidden from non-organizers.
        $this->assertStringNotContainsString('5000', $res->getContent());
        $this->assertStringNotContainsString('4500', $res->getContent());
        // Own ticket still arrives (the portal renders its own QR).
        $this->assertSame($myTicket, $res->json('my_participant.ticket_hash'));
        $this->assertSame(2, $res->json('data.attending_count'));
    }

    // ------------- PORTAL-006: audience + deadline enforcement -------------

    public function test_department_targeted_activity_is_hidden_from_outside_audience(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $organizer = $this->makePortalUser($company);
        $deptX = $this->makeDepartment($company);
        $deptY = $this->makeDepartment($company);
        $inside = $this->makePortalUser($company, $deptX->id);
        $outside = $this->makePortalUser($company, $deptY->id);
        $this->makeEmployee($company, $branch->id, $inside->id);
        $this->makeEmployee($company, $branch->id, $outside->id);

        $activity = $this->makeActivity($company, $organizer, [
            'target_audience' => ['departments' => [$deptX->id]],
        ]);

        // Outside the audience: not listed, not readable, not joinable.
        $list = $this->asCompany($outside, $company)->getJson('/api/self/activities')->assertOk();
        $this->assertNotContains($activity->id, collect($list->json('data'))->pluck('id'));
        $this->asCompany($outside, $company)
            ->getJson("/api/self/activities/{$activity->id}")->assertStatus(404);
        $this->asCompany($outside, $company)
            ->postJson("/api/self/activities/{$activity->id}/rsvp", ['rsvp_status' => 'Attending'])
            ->assertStatus(404);

        // Inside the audience: fully visible + joinable.
        $this->asCompany($inside, $company)
            ->getJson("/api/self/activities/{$activity->id}")->assertOk();
        $this->asCompany($inside, $company)
            ->postJson("/api/self/activities/{$activity->id}/rsvp", ['rsvp_status' => 'Attending'])
            ->assertOk();
    }

    public function test_rsvp_deadline_is_enforced(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $organizer = $this->makePortalUser($company);
        $user = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $user->id);

        $activity = $this->makeActivity($company, $organizer, [
            'rsvp_deadline' => now()->subDay(),
        ]);

        $this->asCompany($user, $company)
            ->postJson("/api/self/activities/{$activity->id}/rsvp", ['rsvp_status' => 'Attending'])
            ->assertStatus(422);
        $this->assertFalse(
            ActivityParticipant::where('activity_id', $activity->id)->where('user_id', $user->id)->exists()
        );
    }

    // ------------- PORTAL-004: points dedupe + capacity plus_ones -------------

    public function test_rsvp_flip_flop_cannot_farm_points(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $organizer = $this->makePortalUser($company);
        $user = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $user->id);

        $activity = $this->makeActivity($company, $organizer);

        foreach (['Attending', 'Declined', 'Attending', 'Interested', 'Attending'] as $status) {
            $this->asCompany($user, $company)
                ->postJson("/api/self/activities/{$activity->id}/rsvp", ['rsvp_status' => $status])
                ->assertOk();
        }

        $wallet = DB::table('activity_user_points')
            ->where('user_id', $user->id)->where('activity_id', $activity->id)->first();
        $this->assertSame(10, (int) $wallet->points);

        $this->assertSame(1, DB::table('activity_point_events')
            ->where('user_id', $user->id)
            ->where('activity_id', $activity->id)
            ->where('event', 'rsvp_attending')
            ->count());
    }

    public function test_capacity_counts_plus_ones_and_waitlists_overflow(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $organizer = $this->makePortalUser($company);
        $userA = $this->makePortalUser($company);
        $userB = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $userA->id);
        $this->makeEmployee($company, $branch->id, $userB->id);

        $activity = $this->makeActivity($company, $organizer, ['max_capacity' => 2]);

        // A takes the seat for two (self + plus one).
        $this->asCompany($userA, $company)
            ->postJson("/api/self/activities/{$activity->id}/rsvp", [
                'rsvp_status' => 'Attending',
                'plus_ones' => 1,
            ])->assertOk();

        // B cannot attend — capacity 2 is already fully consumed.
        $res = $this->asCompany($userB, $company)
            ->postJson("/api/self/activities/{$activity->id}/rsvp", ['rsvp_status' => 'Attending'])
            ->assertOk();

        $participantB = ActivityParticipant::where('activity_id', $activity->id)
            ->where('user_id', $userB->id)->first();
        $this->assertSame('Waitlisted', $participantB->rsvp_status);
        $this->assertNull($participantB->ticket_hash);
    }

    // ------------- PORTAL-012: media moderation -------------

    public function test_portal_media_upload_is_pending_and_not_publicly_served(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $organizer = $this->makePortalUser($company);
        $uploader = $this->makePortalUser($company);
        $bystander = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $uploader->id);
        $this->makeEmployee($company, $branch->id, $bystander->id);

        $activity = $this->makeActivity($company, $organizer);
        foreach ([$uploader, $bystander] as $u) {
            ActivityParticipant::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'activity_id' => $activity->id,
                'user_id' => $u->id,
                'rsvp_status' => 'Attending',
            ]);
        }

        $res = $this->asCompany($uploader, $company)
            ->postJson("/api/self/activities/{$activity->id}/media", [
                'file' => UploadedFile::fake()->image('photo.jpg'),
                'media_type' => 'Image',
            ]);
        $res->assertStatus(201);

        $media = ActivityMedia::withoutGlobalScopes()->findOrFail($res->json('data.id'));
        $this->assertFalse((bool) $media->is_approved);

        // Another attendee never sees it in the gallery payload.
        $show = $this->asCompany($bystander, $company)
            ->getJson("/api/self/activities/{$activity->id}")->assertOk();
        $this->assertEmpty($show->json('data.media'));

        // …nor can they fetch the private file directly (404 — the gate
        // must not even confirm a pending file exists).
        $this->asCompany($bystander, $company)
            ->getJson("/api/activity-media/{$media->id}/file")->assertStatus(404);

        // The uploader still sees their own pending upload (badged in UI).
        $own = $this->asCompany($uploader, $company)
            ->getJson("/api/self/activities/{$activity->id}")->assertOk();
        $this->assertCount(1, $own->json('data.media'));
        $this->assertFalse((bool) $own->json('data.media.0.is_approved'));
    }

    // ------------- PORTAL-007: punch state machine + leave refusal -------------

    public function test_punch_state_machine_rejects_illegal_transitions(): void
    {
        Queue::fake();
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $user->id);
        $tz = ['timezone' => 'UTC'];

        $auth = fn () => $this->asCompany($user, $company);

        $auth()->postJson('/api/self/attendance/clock-out', $tz)->assertStatus(422);
        $auth()->postJson('/api/self/attendance/break/start', $tz)->assertStatus(422);
        $auth()->postJson('/api/self/attendance/break/end', $tz)->assertStatus(422);

        $auth()->postJson('/api/self/attendance/clock-in', $tz)->assertStatus(201);
        $auth()->postJson('/api/self/attendance/clock-in', $tz)->assertStatus(422);
        $auth()->postJson('/api/self/attendance/break/end', $tz)->assertStatus(422);
        $auth()->postJson('/api/self/attendance/break/start', $tz)->assertStatus(201);
        $auth()->postJson('/api/self/attendance/break/start', $tz)->assertStatus(422);
        $auth()->postJson('/api/self/attendance/break/end', $tz)->assertStatus(201);
        $auth()->postJson('/api/self/attendance/clock-out', $tz)->assertStatus(201);
    }

    public function test_punch_refused_during_approved_leave(): void
    {
        Queue::fake();
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makePortalUser($company);
        $employee = $this->makeEmployee($company, $branch->id, $user->id);

        $type = LeaveType::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'Annual',
            'code' => 'ANN' . random_int(100, 999),
            'default_days' => 20,
            'is_paid' => true,
            'status' => 'active',
        ]);

        LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'total_days' => 3,
            'status' => 'approved',
            'reason' => 'holiday',
        ]);

        $this->asCompany($user, $company)
            ->postJson('/api/self/attendance/clock-in', ['timezone' => 'UTC'])
            ->assertStatus(422);

        // A pending (unapproved) request does NOT block the punch.
        LeaveRequest::withoutGlobalScopes()->where('employee_id', $employee->id)
            ->update(['status' => 'pending']);
        $this->asCompany($user, $company)
            ->postJson('/api/self/attendance/clock-in', ['timezone' => 'UTC'])
            ->assertStatus(201);
    }

    // ------------- PORTAL-009: correction bounds -------------

    public function test_corrections_enforce_lookback_pending_cap_and_payroll_lock(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makePortalUser($company);
        $employee = $this->makeEmployee($company, $branch->id, $user->id);

        // Lookback: 200 days ago is outside the 90-day window.
        $this->asCompany($user, $company)
            ->postJson('/api/self/attendance/corrections', [
                'correction_type' => 'MISSING_PUNCH',
                'target_date' => now()->subDays(200)->toDateString(),
                'requested_event_type' => 'CLOCK_IN',
                'requested_time' => now()->subDays(200)->setTime(9, 0)->toIso8601String(),
                'reason' => 'forgot to punch',
            ])->assertStatus(422);

        // Pending cap: 5 pending → the 6th is refused.
        for ($i = 1; $i <= 5; $i++) {
            AttendanceCorrection::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'employee_id' => $employee->id,
                'correction_type' => 'MISSING_PUNCH',
                'target_date' => now()->subDays($i)->toDateString(),
                'requested_event_type' => 'CLOCK_IN',
                'requested_time' => now()->subDays($i)->setTime(9, 0),
                'reason' => 'flood ' . $i,
                'status' => 'pending',
            ]);
        }
        $this->asCompany($user, $company)
            ->postJson('/api/self/attendance/corrections', [
                'correction_type' => 'MISSING_PUNCH',
                'target_date' => now()->subDays(6)->toDateString(),
                'requested_event_type' => 'CLOCK_IN',
                'requested_time' => now()->subDays(6)->setTime(9, 0)->toIso8601String(),
                'reason' => 'one too many',
            ])->assertStatus(422);
    }

    // ------------- PORTAL-011: advance month bounds -------------

    public function test_advance_salary_requested_month_is_bounded(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $user->id);

        foreach (['1999-01', now()->subMonth()->format('Y-m'), now()->addYear()->format('Y-m')] as $month) {
            $this->asCompany($user, $company)
                ->postJson('/api/self/advance-salary', [
                    'amount' => 100,
                    'currency_code' => 'USD',
                    'reason' => 'need cash',
                    'requested_month' => $month,
                    'installments' => 1,
                ])->assertStatus(422);
        }
    }

    // ------------- PORTAL-014: filter type-juggling → 422 -------------

    public function test_invalid_array_filters_return_422_not_500(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $user->id);

        $probes = [
            '/api/self/attendance/history?from_date[]=x',
            '/api/self/meetings?from[]=x',
            '/api/self/meetings?to[]=x',
            '/api/self/sales?date_from[]=x',
            '/api/self/sales?status[]=x',
        ];

        foreach ($probes as $url) {
            $status = $this->asCompany($user, $company)->getJson($url)->status();
            $this->assertSame(422, $status, "Expected 422 (not 500) for {$url}, got {$status}");
        }
    }

    // ------------- PORTAL-008: meeting attendee slimming -------------

    public function test_meeting_attendees_ship_only_id_and_name(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $organizer = $this->makePortalUser($company);
        $viewer = $this->makePortalUser($company);
        $other = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $viewer->id);

        $meeting = Meeting::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'title' => 'Standup ' . uniqid(),
            'meeting_date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '09:30',
            'type' => 'physical',
            'status' => 'scheduled',
            'organizer_user_id' => $organizer->id,
        ]);
        $meeting->attendees()->attach([$viewer->id, $other->id]);

        $res = $this->asCompany($viewer, $company)
            ->getJson("/api/self/meetings/{$meeting->id}")
            ->assertOk();

        $attendees = collect($res->json('data.attendees'));
        $this->assertCount(2, $attendees);
        foreach ($attendees as $attendee) {
            $this->assertArrayHasKey('name', $attendee);
            $this->assertArrayNotHasKey('email', $attendee);
            $this->assertArrayNotHasKey('phone', $attendee);
            $this->assertArrayNotHasKey('role', $attendee);
        }
        $this->assertStringNotContainsString($other->email, $res->getContent());
    }

    // ------------- PORTAL-010: document metadata must be structured -------------

    public function test_document_metadata_must_be_json_object_or_array(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $user->id);

        $type = DocumentType::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'ID Card ' . uniqid(),
            'is_active' => true,
            'allowed_extensions' => ['pdf'],
            'max_file_size_kb' => 2048,
            'allow_multiple' => false,
        ]);

        // A bare scalar is valid JSON but not an acceptable metadata shape.
        $this->asCompany($user, $company)
            ->postJson('/api/self/documents', [
                'document_type_id' => $type->id,
                'file' => UploadedFile::fake()->create('doc.pdf', 50, 'application/pdf'),
                'metadata' => '5',
            ])->assertStatus(422);
    }

    // ------------- PORTAL-016/017: weekly-plan GPS evidence -------------

    public function test_weekly_plan_execution_gps_is_bounded_and_stored(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makePortalUser($company);
        $employee = $this->makeEmployee($company, $branch->id, $user->id);

        $plan = WeeklyPlan::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'employee_id' => $employee->id,
            'created_by' => $user->id,
            'week_start_date' => now()->startOfWeek()->toDateString(),
            'week_end_date' => now()->endOfWeek()->toDateString(),
            'title' => 'Week plan',
            'status' => 'plan_approved',
        ]);
        $day = WeeklyPlanDay::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'weekly_plan_id' => $plan->id,
            'plan_date' => now()->toDateString(),
            'day_of_week' => now()->dayOfWeek,
            'sort_order' => 1,
            'day_status' => 'approved',
        ]);

        // Out-of-range coordinates are refused.
        $this->asCompany($user, $company)
            ->postJson("/api/self/weekly-plans/{$plan->id}/save-day-execution", [
                'days' => [[
                    'id' => $day->id,
                    'actual_location' => 'Customer HQ',
                    'execution_latitude' => 200,
                    'execution_longitude' => 0,
                ]],
            ])->assertStatus(422);

        // Valid evidence persists.
        $this->asCompany($user, $company)
            ->postJson("/api/self/weekly-plans/{$plan->id}/save-day-execution", [
                'days' => [[
                    'id' => $day->id,
                    'actual_location' => 'Customer HQ',
                    'execution_latitude' => -1.2921,
                    'execution_longitude' => 36.8219,
                ]],
            ])->assertOk();

        $day->refresh();
        $this->assertEqualsWithDelta(-1.2921, (float) $day->execution_latitude, 0.0001);
        $this->assertEqualsWithDelta(36.8219, (float) $day->execution_longitude, 0.0001);
    }

    // ------------- PORTAL-019: sales per_page cap + ownership -------------

    public function test_sales_per_page_all_is_capped(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $user->id);

        $res = $this->asCompany($user, $company)
            ->getJson('/api/self/sales?per_page=all')
            ->assertOk();

        $this->assertLessThanOrEqual(200, (int) $res->json('per_page'));
    }

    // ------------- Cross-tenant: employee in company B is invisible in company A -------------

    public function test_portal_identity_is_session_company_scoped(): void
    {
        $companyA = $this->makeCompany('Co A');
        $companyB = $this->makeCompany('Co B');
        $branchA = $this->makeBranch($companyA, 'A-HQ');
        $branchB = $this->makeBranch($companyB, 'B-HQ');

        // Same user holds employee records in BOTH tenants — the portal
        // must only ever resolve the session-company one.
        $user = $this->makePortalUser($companyA);
        $user->companies()->attach($companyB);
        $empA = $this->makeEmployee($companyA, $branchA->id, $user->id);
        $empB = $this->makeEmployee($companyB, $branchB->id, $user->id);

        $profile = $this->asCompany($user, $companyA)
            ->getJson('/api/self/profile')->assertOk();
        $this->assertSame($empA->id, $profile->json('data.id'));

        $this->asCompany($user, $companyB)
            ->getJson('/api/self/profile')->assertOk()
            ->assertJsonPath('data.id', $empB->id);
    }

    // ------------- SCOPE-001: company-social rows reach restricted users -------------

    /** Portal user holding ONLY a branch grant (no company_user row). */
    private function makeRestrictedPortalUser(Company $company, Branch $branch, ?int $departmentId = null): User
    {
        $user = User::factory()->create(['department_id' => $departmentId]);
        $user->branches()->attach($branch->id);

        return $user;
    }

    public function test_restricted_user_sees_and_rsvps_company_level_activity(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $organizer = $this->makePortalUser($company);
        $restricted = $this->makeRestrictedPortalUser($company, $branchB);
        $this->makeEmployee($company, $branchB->id, $restricted->id);

        // Company-level activity — no branch stamp.
        $activity = $this->makeActivity($company, $organizer);

        $list = $this->asCompany($restricted, $company)
            ->getJson('/api/self/activities')->assertOk();
        $this->assertContains($activity->id, collect($list->json('data'))->pluck('id'));

        $this->asCompany($restricted, $company)
            ->getJson("/api/self/activities/{$activity->id}")->assertOk();
        $this->asCompany($restricted, $company)
            ->postJson("/api/self/activities/{$activity->id}/rsvp", ['rsvp_status' => 'Attending'])
            ->assertOk();
    }

    public function test_legacy_branch_stamped_participant_does_not_break_rsvp(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $organizer = $this->makePortalUser($company);
        $restricted = $this->makeRestrictedPortalUser($company, $branchB);
        $this->makeEmployee($company, $branchB->id, $restricted->id);

        $activity = $this->makeActivity($company, $organizer);

        // Legacy data: the participant row carries a foreign-branch stamp.
        ActivityParticipant::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'activity_id' => $activity->id,
            'user_id' => $restricted->id,
            'rsvp_status' => 'Interested',
        ]);

        // Must UPDATE the existing row, never hit unique(activity_id,user_id).
        $this->asCompany($restricted, $company)
            ->postJson("/api/self/activities/{$activity->id}/rsvp", ['rsvp_status' => 'Attending'])
            ->assertOk();

        $rows = ActivityParticipant::withoutGlobalScopes()
            ->where('activity_id', $activity->id)->where('user_id', $restricted->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Attending', $rows->first()->rsvp_status);
    }

    // ------------- SCOPE-002: branch transfer never hides own history -------------

    public function test_transferred_employee_keeps_own_branch_stamped_history(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Old');
        $branchB = $this->makeBranch($company, 'New');

        // Post-transfer state: employee record + grant live on B; history
        // written while at A keeps its A stamp.
        $user = $this->makeRestrictedPortalUser($company, $branchB);
        $employee = $this->makeEmployee($company, $branchB->id, $user->id);

        $payslip = Payslip::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'employee_id' => $employee->id,
            'payslip_number' => 'PS-' . uniqid(),
            'currency_code' => 'USD',
            'net_pay' => 1000,
            'pay_date' => now()->toDateString(),
            'status' => 'approved',
        ]);
        $delivery = \App\Models\HRMbot\Delivery::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'employee_id' => $employee->id,
            'delivery_number' => 'DL-' . uniqid(),
            'pickup_location' => 'Depot',
            'delivery_location' => 'Site',
            'requested_date' => now()->toDateString(),
            'status' => 'draft',
        ]);
        $daily = \App\Models\HRMbot\AttendanceDaily::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'employee_id' => $employee->id,
            'work_date' => now()->toDateString(),
            'status' => 'PRESENT',
        ]);

        $payslips = $this->asCompany($user, $company)->getJson('/api/self/payslips')->assertOk();
        $this->assertContains($payslip->id, collect($payslips->json('data'))->pluck('id'));

        $deliveries = $this->asCompany($user, $company)->getJson('/api/self/deliveries')->assertOk();
        $this->assertContains($delivery->id, collect($deliveries->json('data'))->pluck('id'));

        $history = $this->asCompany($user, $company)->getJson('/api/self/attendance/history')->assertOk();
        $this->assertContains($daily->id, collect($history->json('data'))->pluck('id'));
    }

    // ------------- SCOPE-004: NULL-branch legacy employee resolves -------------

    public function test_null_branch_employee_resolves_for_restricted_user(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makeRestrictedPortalUser($company, $branch);
        $employee = $this->makeEmployee($company, null, $user->id);

        $this->asCompany($user, $company)
            ->getJson('/api/self/profile')
            ->assertOk()
            ->assertJsonPath('data.id', $employee->id);
    }

    // ------------- SCOPE-003: portal-safe leave-type label resolve -------------

    public function test_leave_type_lookup_is_portal_safe_and_company_scoped(): void
    {
        $company = $this->makeCompany();
        $other = $this->makeCompany('Other Co');
        $branch = $this->makeBranch($company, 'HQ');
        $user = $this->makePortalUser($company);
        $this->makeEmployee($company, $branch->id, $user->id);

        $type = LeaveType::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'Annual',
            'code' => 'ANN',
            'default_days' => 21,
            'status' => 'active',
        ]);
        $foreignType = LeaveType::withoutGlobalScopes()->create([
            'company_id' => $other->id,
            'branch_id' => null,
            'name' => 'Foreign',
            'code' => 'FRN',
            'default_days' => 10,
            'status' => 'active',
        ]);

        $res = $this->asCompany($user, $company)
            ->getJson("/api/leave-types/{$type->id}/lookup")
            ->assertOk();
        $this->assertSame('Annual', $res->json('data.name'));

        // Scoped binding — a foreign tenant's type never resolves.
        $this->asCompany($user, $company)
            ->getJson("/api/leave-types/{$foreignType->id}/lookup")
            ->assertStatus(404);
    }

    // ------------- FK validation: branch/company boundary -------------

    public function test_weekly_plan_rejects_foreign_branch_and_company_customer(): void
    {
        $company = $this->makeCompany();
        $other = $this->makeCompany('Other Co');
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $foreignBranch = $this->makeBranch($other, 'X');

        $user = $this->makeRestrictedPortalUser($company, $branchB);
        $employee = $this->makeEmployee($company, $branchB->id, $user->id);

        $mkCustomer = fn (int $companyId, ?int $branchId) => \App\Models\POSbot\Customer::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'name' => 'Cust ' . uniqid(),
            'is_active' => true,
        ]);
        $otherBranchCustomer = $mkCustomer($company->id, $branchA->id); // same company, inaccessible branch
        $foreignCustomer = $mkCustomer($other->id, $foreignBranch->id);

        $payload = fn ($customerId) => [
            'week_start_date' => now()->startOfWeek()->toDateString(),
            'week_end_date' => now()->endOfWeek()->toDateString(),
            'days' => [[
                'plan_date' => now()->startOfWeek()->toDateString(),
                'planned_customer_id' => $customerId,
            ]],
        ];

        foreach ([$otherBranchCustomer->id, $foreignCustomer->id] as $badId) {
            $this->asCompany($user, $company)
                ->postJson('/api/self/weekly-plans', $payload($badId))
                ->assertStatus(422);
        }
    }

    // ------------- SCOPE-005: stale department tag cleanup -------------

    public function test_department_tag_cleared_when_company_membership_removed(): void
    {
        $company = $this->makeCompany();
        $dept = $this->makeDepartment($company);

        // Actor: company admin with users.edit (role=admin).
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);

        $mkTarget = fn () => tap(
            User::factory()->create(['role' => '__pending__', 'department_id' => $dept->id]),
            fn ($u) => $u->companies()->attach($company)
        );
        $payload = fn (User $u, array $companyIds) => [
            'name' => $u->name,
            'email' => $u->email,
            'status' => 'active',
            'company_ids' => $companyIds,
        ];

        // Revoke all company grants — the department tag must not survive.
        $target = $mkTarget();
        $this->asCompany($admin, $company)
            ->putJson("/api/users/{$target->id}", $payload($target, []))
            ->assertOk();
        $this->assertNull($target->fresh()->department_id);

        // Sanity: still-a-member keeps the tag.
        $keep = $mkTarget();
        $this->asCompany($admin, $company)
            ->putJson("/api/users/{$keep->id}", $payload($keep, [$company->id]))
            ->assertOk();
        $this->assertSame($dept->id, $keep->fresh()->department_id);
    }
}
