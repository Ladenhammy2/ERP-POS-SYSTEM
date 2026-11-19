<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Department;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\Holiday;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\LeaveType;
use App\Models\HRMbot\Meeting;
use App\Models\HRMbot\PayrollPeriod;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantCalendarHandlersTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->companies()->attach($company);
        $this->actingAs($admin);
        return [$admin, $company];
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

    private function employee(User $user, Company $company, string $first = 'Emp', ?int $deptId = null): Employee
    {
        return Employee::create([
            'employee_number' => 'E' . rand(10000, 99999),
            'first_name' => $first, 'last_name' => 'Test',
            'email' => strtolower($first) . rand(1000, 9999) . '@test.local',
            'job_title' => 'Tester', 'salary_1' => 0, 'currency_1' => 'USD',
            'department_id' => $deptId, 'user_id' => $user->id,
            'status' => 'active',
        ]);
    }

    private function meeting(User $organizer, array $attrs = [], array $attendeeIds = []): Meeting
    {
        $m = Meeting::create(array_merge([
            'title' => 'Sync ' . rand(100, 999),
            'meeting_date' => now()->addDays(3)->toDateString(),
            'start_time' => '10:00', 'end_time' => '11:00',
            'type' => 'physical', 'status' => 'scheduled',
            'organizer_user_id' => $organizer->id,
        ], $attrs));
        if ($attendeeIds) {
            $m->attendees()->attach($attendeeIds);
        }
        return $m;
    }

    /** The regression this file exists for — a declared tool can never fatal. */
    public function test_no_declared_handler_is_missing(): void
    {
        $ref = new \ReflectionClass(ToolCatalog::class);
        $missing = [];
        $defs = $ref->getDefaultProperties();
        array_walk_recursive($defs, function ($item, $key) use (&$missing, $ref) {
            if ($key === 'handler' && is_string($item) && ! $ref->hasMethod($item)) {
                $missing[] = $item;
            }
        });
        $this->assertSame([], array_unique($missing), 'Declared tools with no handler method');
    }

    public function test_get_event_history_shows_audit_rows_and_respects_privacy(): void
    {
        [$admin, $company] = $this->context();
        $m = $this->meeting($admin, ['title' => 'Board Review']);
        AuditLog::create(['module' => 'meeting', 'action' => 'created', 'subject_type' => 'Meeting',
            'subject_id' => $m->id, 'user_id' => $admin->id, 'description' => 'made it',
            'old_values' => null, 'new_values' => ['title' => 'Board Review']]);
        AuditLog::create(['module' => 'meeting', 'action' => 'updated', 'subject_type' => 'Meeting',
            'subject_id' => $m->id, 'user_id' => $admin->id, 'description' => 'moved it',
            'old_values' => ['start_time' => '10:00'], 'new_values' => ['start_time' => '11:00']]);
        AuditLog::create(['module' => 'meeting', 'action' => 'created', 'subject_type' => 'Meeting',
            'subject_id' => 999999, 'user_id' => $admin->id, 'description' => 'other meeting']);

        $res = ToolCatalog::execute('get_event_history', ['event_number' => (string) $m->id], $admin);
        $this->assertStringContainsString('2', $res['summary']);
        $rows = collect($res['table']['rows']);
        $this->assertSame(['created', 'updated'], $rows->pluck('action')->all());
        $this->assertSame('start_time', $rows->last()['changed']);
        $this->assertSame($admin->name, $rows->first()['by']);

        // Private meeting owned by a stranger: the tool cannot even confirm it exists.
        $stranger = $this->member($company, ['meetings.view']);
        $secret = $this->meeting($stranger, ['title' => 'Secret', 'is_private' => true]);
        $out = ToolCatalog::execute('get_event_history', ['event_number' => (string) $secret->id], $admin);
        $this->assertStringContainsString('No meeting found', $out['summary']);
    }

    public function test_search_events_visibility_and_filters(): void
    {
        [$admin, $company] = $this->context();
        $other = $this->member($company, []);
        $date = now()->addDays(2)->toDateString();

        $public = $this->meeting($other, ['title' => 'Town Hall', 'type' => 'virtual',
            'meeting_link' => 'https://meet.example.com/x', 'meeting_date' => $date]);
        $privateOfOther = $this->meeting($other, ['title' => 'Private One', 'is_private' => true, 'meeting_date' => $date]);
        $mineInvited = $this->meeting($other, ['title' => 'Joined Review', 'meeting_date' => $date], [$admin->id]);
        $cancelled = $this->meeting($admin, ['title' => 'Dead Meet', 'status' => 'cancelled', 'meeting_date' => $date]);

        // Staff view: every non-private meeting + own — never the stranger's private one.
        $staff = $this->member($company, ['meetings.view']);
        $this->actingAs($staff);
        $res = ToolCatalog::execute('search_events', ['from_date' => $date, 'to_date' => $date], $staff);
        $titles = collect($res['table']['rows'])->pluck('title')->all();
        $this->assertContains('Town Hall', $titles);
        $this->assertNotContains('Private One', $titles);

        // Admin (role bypass → staff): every non-private meeting — still never Private One.
        $this->actingAs($admin);
        $all = ToolCatalog::execute('search_events', ['from_date' => $date, 'to_date' => $date], $admin);
        $allTitles = collect($all['table']['rows'])->pluck('title')->all();
        $this->assertContains('Town Hall', $allTitles);
        $this->assertContains('Joined Review', $allTitles);
        $this->assertNotContains('Private One', $allTitles);

        // Plain employee with no calendar permissions: ONLY meetings they
        // organize or attend — another person's public meeting is invisible.
        $bystander = $this->member($company, []);
        $this->actingAs($bystander);
        $own = ToolCatalog::execute('search_events', ['from_date' => $date, 'to_date' => $date], $bystander);
        $this->assertSame([], $own['table']['rows']);
        $this->actingAs($other); // $other organizes all three fixtures — sees own private too
        $organizerView = ToolCatalog::execute('search_events', ['from_date' => $date, 'to_date' => $date], $other);
        $orgTitles = collect($organizerView['table']['rows'])->pluck('title')->all();
        $this->assertContains('Town Hall', $orgTitles);
        $this->assertContains('Private One', $orgTitles); // own private is visible to its organizer
        $this->assertNotContains('Dead Meet', $orgTitles);

        // Filters: query text, type, organizer name.
        $this->actingAs($staff);
        $byQuery = ToolCatalog::execute('search_events', ['query' => 'Town'], $staff);
        $this->assertSame(['Town Hall'], collect($byQuery['table']['rows'])->pluck('title')->all());
        $byType = ToolCatalog::execute('search_events', ['event_type' => 'bogus'], $staff);
        $this->assertStringContainsString('physical, virtual or hybrid', $byType['summary']);
    }

    public function test_get_team_calendar_masks_reasons(): void
    {
        [$admin, $company] = $this->context();
        $dept = Department::create(['name' => 'Ops', 'code' => 'OPS', 'status' => 'active']);
        $u1 = $this->member($company, []);
        $u2 = $this->member($company, []);
        $e1 = $this->employee($u1, $company, 'Away', $dept->id);
        $e2 = $this->employee($u2, $company, 'Busy', $dept->id);

        $monday = now()->startOfWeek()->addWeek()->toDateString(); // guaranteed weekday
        $lt = LeaveType::create(['name' => 'Annual', 'code' => 'ANN', 'status' => 'active']);
        LeaveRequest::create(['employee_id' => $e1->id, 'leave_type_id' => $lt->id,
            'start_date' => $monday, 'end_date' => $monday, 'total_days' => 1, 'status' => 'approved']);
        $this->meeting($u2, ['meeting_date' => $monday, 'title' => 'Ops Standup']);

        $staff = $this->member($company, ['meetings.view']);
        $this->actingAs($staff);
        $res = ToolCatalog::execute('get_team_calendar', [
            'department_code' => 'OPS', 'from_date' => $monday, 'to_date' => $monday], $staff);

        $rows = collect($res['table']['rows'])->keyBy(fn ($r) => $r['employee']);
        $this->assertSame('Away', $rows['Away Test']['status']);
        $this->assertSame('Busy', $rows['Busy Test']['status']);
        // No reason, no leave type, no meeting title anywhere in the payload.
        $flat = json_encode($res);
        $this->assertStringNotContainsString('Annual', $flat);
        $this->assertStringNotContainsString('Ops Standup', $flat);
        $this->assertStringContainsString('never shown', $res['summary']);

        // Plain employee cannot see other people's calendars.
        $plain = $this->member($company, []);
        $this->actingAs($plain);
        $denied = ToolCatalog::execute('get_team_calendar', [
            'from_date' => $monday, 'to_date' => $monday], $plain);
        $this->assertStringContainsString("don't have permission", $denied['summary']);
    }

    public function test_get_company_calendar_layers_and_payroll_gate(): void
    {
        [$admin, $company] = $this->context();
        $from = now()->startOfMonth()->toDateString();
        $to = now()->endOfMonth()->toDateString();

        Holiday::create(['name' => 'Founders Day', 'holiday_date' => $from, 'status' => 'confirmed']);
        Holiday::create(['name' => 'Old Day', 'holiday_date' => $from, 'status' => 'withdrawn', 'withdrawn_reason' => 'cancelled']);
        $this->meeting($admin, ['title' => 'Open Meet', 'meeting_date' => $from]);
        $this->meeting($admin, ['title' => 'Hidden Meet', 'meeting_date' => $from, 'is_private' => true]);
        $this->meeting($admin, ['title' => 'Dead Meet', 'meeting_date' => $from, 'status' => 'cancelled']);
        PayrollPeriod::create(['name' => 'March', 'start_date' => $from, 'end_date' => $to, 'status' => 'open']);

        // With payroll permission (admin) → all three layers.
        $res = ToolCatalog::execute('get_company_calendar', ['from_date' => $from, 'to_date' => $to], $admin);
        $labels = collect($res['table']['rows'])->pluck('label')->all();
        $this->assertContains('Founders Day', $labels);
        $this->assertContains('Old Day', $labels); // shown with withdrawn status
        $this->assertContains('Open Meet', $labels);
        $this->assertNotContains('Hidden Meet', $labels);
        $this->assertNotContains('Dead Meet', $labels);
        $this->assertContains('Payroll period (open)', $labels);

        // Without payroll permission → payroll layer hidden, honestly flagged.
        $staff = $this->member($company, ['meetings.view']);
        $this->actingAs($staff);
        $noPay = ToolCatalog::execute('get_company_calendar', ['from_date' => $from, 'to_date' => $to], $staff);
        $labels2 = collect($noPay['table']['rows'])->pluck('label')->all();
        $this->assertNotContains('Payroll period (open)', $labels2);
        $this->assertContains('Founders Day', $labels2);
        $this->assertStringContainsString('payroll', $noPay['summary']);
    }

    public function test_list_rooms_reports_unsupported(): void
    {
        [$admin] = $this->context();
        $res = ToolCatalog::execute('list_rooms', [], $admin);
        $this->assertStringContainsString('no room booking', $res['summary']);
    }

    public function test_event_form_schema_matches_live_rules(): void
    {
        [$admin] = $this->context();
        $res = ToolCatalog::execute('get_event_form_schema', [], $admin);
        $fields = collect($res['data']['fields'])->keyBy('field');
        $this->assertTrue($fields['title']['required']);
        $this->assertTrue($fields['meeting_date']['required']);
        $this->assertSame(['physical', 'virtual', 'hybrid'], $fields['type']['allowed']);
        $this->assertStringContainsString('required_unless', $fields['start_time']['conditionally_required']);
        // Same count as the controller contract — no invented fields.
        $live = app(\App\Http\Controllers\HRMbot\MeetingController::class)->rules();
        $this->assertSame(count($live), $fields->count());
    }

    public function test_set_event_reminder_cycle_and_guards(): void
    {
        [$admin, $company] = $this->context();
        $attendee = $this->member($company, []);
        $m = $this->meeting($admin, ['title' => 'Reminder Meet'], [$attendee->id]);

        // Attendee sets custom offsets — replaces system sends.
        $res = ToolCatalog::execute('set_event_reminder', [
            'event_number' => (string) $m->id, 'reminders' => ['1h', '30m']], $attendee);
        $this->assertStringContainsString('1h', $res['summary']);
        $pivot = DB::table('meeting_user')->where('meeting_id', $m->id)->where('user_id', $attendee->id)->first();
        $this->assertSame([60, 30], json_decode($pivot->custom_reminders, true));
        $this->assertNull($pivot->reminders_sent);

        // 'default' restores the system sends and clears the sent flags.
        ToolCatalog::execute('set_event_reminder', [
            'event_number' => (string) $m->id, 'reminders' => ['default']], $attendee);
        $pivot2 = DB::table('meeting_user')->where('meeting_id', $m->id)->where('user_id', $attendee->id)->first();
        $this->assertNull($pivot2->custom_reminders);

        // Empty list = opt out of all reminders.
        ToolCatalog::execute('set_event_reminder', [
            'event_number' => (string) $m->id, 'reminders' => []], $attendee);
        $pivot3 = DB::table('meeting_user')->where('meeting_id', $m->id)->where('user_id', $attendee->id)->first();
        $this->assertSame('[]', $pivot3->custom_reminders);

        // Guards: organizer can't set attendee reminders; strangers can't either; junk refused.
        $org = ToolCatalog::execute('set_event_reminder', [
            'event_number' => (string) $m->id, 'reminders' => ['15m']], $admin);
        $this->assertStringContainsString('organize', $org['summary']);
        $stranger = $this->member($company, ['meetings.view']);
        $out = ToolCatalog::execute('set_event_reminder', [
            'event_number' => (string) $m->id, 'reminders' => ['15m']], $stranger);
        $this->assertStringContainsString('attendees', $out['summary']);
        $bad = ToolCatalog::execute('set_event_reminder', [
            'event_number' => (string) $m->id, 'reminders' => ['soonish']], $attendee);
        $this->assertStringContainsString('must be minutes', $bad['summary']);
        $tooFar = ToolCatalog::execute('set_event_reminder', [
            'event_number' => (string) $m->id, 'reminders' => ['3d']], $attendee);
        $this->assertStringContainsString('1440', $tooFar['summary']);
    }

    public function test_calendar_subscription_link_secret_and_stable(): void
    {
        [$admin] = $this->context();
        $first = ToolCatalog::execute('get_calendar_subscription_link', [], $admin);
        $url = $first['data']['url'];
        $this->assertMatchesRegularExpression('#/calendar/feed/[A-Za-z0-9]{48}\.ics$#', $url);
        $this->assertStringContainsString('secret', $first['summary']);

        // Token is stable — second call returns the same URL.
        $second = ToolCatalog::execute('get_calendar_subscription_link', [], $admin);
        $this->assertSame($url, $second['data']['url']);

        // Layer filter maps 'document' to the real document_expiry layer.
        $filtered = ToolCatalog::execute('get_calendar_subscription_link',
            ['layers' => ['meeting', 'document', 'bogus']], $admin);
        $this->assertStringContainsString('?layers=meeting,document_expiry', $filtered['data']['url']);
        $this->assertSame(['meeting', 'document_expiry'], $filtered['data']['layers_included']);

        // A second user gets a DIFFERENT token — feeds are per-user secrets.
        $other = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $otherUrl = ToolCatalog::execute('get_calendar_subscription_link', [], $other);
        $this->assertNotSame($url, $otherUrl['data']['url']);
    }

    public function test_create_holiday_preview_confirm_and_fanout(): void
    {
        Notification::fake();
        [$admin, $company] = $this->context();
        $org = $this->member($company, []);
        $date = now()->addDays(10)->toDateString();
        $this->meeting($org, ['title' => 'Collision', 'meeting_date' => $date]);

        // Preview shows real impact, writes nothing.
        $preview = ToolCatalog::execute('create_holiday', [
            'name' => 'Unity Day', 'date' => $date, 'preview' => true], $admin);
        $this->assertSame(1, $preview['data']['affected_meetings']);
        $this->assertDatabaseMissing('holidays', ['name' => 'Unity Day']);

        // First real call issues a token — still nothing written.
        $first = ToolCatalog::execute('create_holiday', ['name' => 'Unity Day', 'date' => $date], $admin);
        $token = $first['data']['confirm_token'] ?? null;
        $this->assertNotNull($token);
        $this->assertDatabaseMissing('holidays', ['name' => 'Unity Day']);

        // Confirmed → company-wide row + the organizer gets the impact notification.
        $done = ToolCatalog::execute('create_holiday', [
            'name' => 'Unity Day', 'date' => $date, 'confirmation_token' => $token], $admin);
        $this->assertStringContainsString('declared', $done['summary']);
        $holiday = Holiday::where('name', 'Unity Day')->first();
        $this->assertNotNull($holiday);
        $this->assertNull($holiday->branch_id);
        $this->assertSame('confirmed', $holiday->status);
        Notification::assertSentTo($org, \App\Notifications\HolidayImpactNotification::class);
        $this->assertDatabaseHas('audit_logs', ['module' => 'holiday', 'action' => 'created', 'subject_id' => $holiday->id]);
    }

    public function test_withdraw_holiday_flow_and_guards(): void
    {
        Notification::fake();
        [$admin, $company] = $this->context();
        $holiday = Holiday::create(['name' => 'Old Fest', 'holiday_date' => now()->addDays(5)->toDateString(), 'status' => 'confirmed']);

        // Reason is mandatory before any preview/token.
        $noReason = ToolCatalog::execute('withdraw_holiday', ['holiday_id' => (string) $holiday->id], $admin);
        $this->assertStringContainsString('reason', strtolower($noReason['summary']));

        // Preview → confirm → row stays as withdrawn with the reason.
        $first = ToolCatalog::execute('withdraw_holiday', [
            'holiday_id' => (string) $holiday->id, 'reason' => 'Moved to next week'], $admin);
        $token = $first['data']['confirm_token'] ?? null;
        $this->assertNotNull($token);
        $this->assertSame('confirmed', $holiday->fresh()->status);

        $done = ToolCatalog::execute('withdraw_holiday', [
            'holiday_id' => (string) $holiday->id, 'reason' => 'Moved to next week',
            'confirmation_token' => $token], $admin);
        $this->assertStringContainsString('withdrawn', $done['summary']);
        $fresh = $holiday->fresh();
        $this->assertSame('withdrawn', $fresh->status);
        $this->assertSame('Moved to next week', $fresh->withdrawn_reason);
        $this->assertDatabaseHas('holidays', ['id' => $holiday->id]); // audit record stays

        // Already-withdrawn and unknown ids refuse cleanly.
        $again = ToolCatalog::execute('withdraw_holiday', [
            'holiday_id' => (string) $holiday->id, 'reason' => 'x'], $admin);
        $this->assertStringContainsString('already withdrawn', $again['summary']);
        $missing = ToolCatalog::execute('withdraw_holiday', [
            'holiday_id' => '999999', 'reason' => 'x'], $admin);
        $this->assertStringContainsString('No holiday', $missing['summary']);
    }

    public function test_how_to_routes_calendar_and_holiday_guides(): void
    {
        [$admin] = $this->context();
        $meetings = ToolCatalog::execute('how_to', ['topic' => 'how do I cancel a meeting'], $admin);
        $this->assertStringContainsString('Calendar & meetings', $meetings['title']);
        $this->assertSame('meetings', $meetings['action']['key']);
        $this->assertStringContainsString('private', implode(' ', $meetings['steps']));

        $holidays = ToolCatalog::execute('how_to', ['topic' => 'declare a public holiday'], $admin);
        $this->assertStringContainsString('Holidays', $holidays['title']);
        $this->assertSame('attendance', $holidays['action']['key']);
        $this->assertStringContainsString('company-wide', implode(' ', $holidays['steps']));

        // And the new destinations resolve for the navigate tool.
        $nav = ToolCatalog::execute('navigate', ['destination' => 'meetings'], $admin);
        $this->assertSame('meetings', $nav['action']['key']);
    }

    public function test_holiday_tools_require_manage_permission(): void
    {
        [$admin, $company] = $this->context();
        $plain = $this->member($company, []); // no attendance.holiday.manage
        $this->actingAs($plain);

        $create = ToolCatalog::execute('create_holiday', ['name' => 'Nope', 'date' => now()->toDateString()], $plain);
        $this->assertArrayHasKey('error', $create);
        $holiday = Holiday::create(['name' => 'Firm Day', 'holiday_date' => now()->toDateString(), 'status' => 'confirmed']);
        $withdraw = ToolCatalog::execute('withdraw_holiday', ['holiday_id' => (string) $holiday->id, 'reason' => 'x'], $plain);
        $this->assertArrayHasKey('error', $withdraw);
        $this->assertSame('confirmed', $holiday->fresh()->status); // untouched
    }
}
