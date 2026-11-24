<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityBadge;
use App\Models\HRMbot\ActivityMedia;
use App\Models\HRMbot\ActivityParticipant;
use App\Models\HRMbot\ActivityUserBadge;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantActivityToolsTest extends TestCase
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

    private function member(Company $company, string $name = 'Member'): User
    {
        $role = Role::firstOrCreate(['code' => 'employee'], ['name' => 'Employee', 'status' => 'active']);
        $u = User::factory()->create(['name' => $name, 'role' => $role->code, 'status' => 'active']);
        $u->companies()->attach($company);
        return $u;
    }

    private function activity(Company $company, array $over = []): Activity
    {
        return Activity::create(array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'title' => 'Team Day',
            'category' => 'TeamBuilding',
            'location_type' => 'InPerson',
            'venue_address_or_link' => 'HQ Rooftop',
            'start_datetime' => now()->addDays(5)->setTime(14, 0),
            'end_datetime' => now()->addDays(5)->setTime(18, 0),
            'status' => 'Draft',
        ], $over));
    }

    /** Admin-created activity, published through the tool — invites members. */
    private function published(User $actor, array $over = []): Activity
    {
        $res = $this->confirm('create_activity', array_merge([
            'title' => 'Team Day', 'category' => 'team building',
            'start' => now()->addDays(5)->setTime(14, 0)->toDateTimeString(),
            'end' => now()->addDays(5)->setTime(18, 0)->toDateTimeString(),
            'location_type' => 'in person', 'venue' => 'HQ Rooftop',
        ], $over), $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $a = Activity::latest('id')->firstOrFail();
        $res = $this->confirm('publish_activity', ['activity' => 'Team Day'], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        return $a->fresh();
    }

    // =====================================================================

    public function test_create_publish_lifecycle_invites_audience(): void
    {
        Notification::fake();
        [$actor, $company] = $this->context();
        $m1 = $this->member($company, 'Alice');
        $m2 = $this->member($company, 'Bob');

        // Preview writes nothing.
        $args = [
            'title' => 'Team Day', 'category' => 'team building',
            'start' => now()->addDays(5)->toDateTimeString(),
            'end' => now()->addDays(5)->addHours(4)->toDateTimeString(),
        ];
        $preview = ToolCatalog::execute('create_activity', $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertSame(0, Activity::count());

        $res = ToolCatalog::execute('create_activity', $args + [
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $a = Activity::firstOrFail();
        $this->assertSame('Draft', $a->status);
        $this->assertSame('TeamBuilding', $a->category);
        $this->assertNull($a->branch_id);

        // Publish preview reports the invite count; publish creates roster + notifies.
        $pub = $this->confirm('publish_activity', ['activity' => 'Team Day'], $actor);
        $this->assertStringContainsStringIgnoringCase('published', $pub['summary']);
        $this->assertSame('Published', $a->fresh()->status);
        $this->assertSame(3, $a->participants()->count()); // admin + 2 members
        Notification::assertSentTo($m1, \App\Notifications\ActivityPublishedNotification::class);
        Notification::assertSentTo($m2, \App\Notifications\ActivityPublishedNotification::class);

        // Only a draft publishes — republish refused.
        $again = ToolCatalog::execute('publish_activity', ['activity' => 'Team Day'], $actor);
        $this->assertStringContainsStringIgnoringCase('draft', $again['summary']);
    }

    public function test_department_targeting_limits_audience(): void
    {
        Notification::fake();
        [$actor, $company] = $this->context();
        $dept = \App\Models\HRMbot\Department::create(['company_id' => $company->id, 'name' => 'Sales', 'code' => 'SAL', 'status' => 'active']);
        $inDept = $this->member($company, 'Sales Person');
        $inDept->update(['department_id' => $dept->id]);
        $outsider = $this->member($company, 'Other Person');

        $a = $this->activity($company, ['status' => 'Draft', 'target_audience' => ['departments' => [$dept->id]]]);
        $res = $this->confirm('publish_activity', ['activity' => 'Team Day'], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame(1, $a->participants()->count());
        $this->assertSame($inDept->id, $a->participants()->first()->user_id);
    }

    public function test_member_portal_rsvp_and_visibility(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company, 'Alice');
        $a = $this->published($actor);

        $this->actingAs($member);
        Session::put('current_company_id', $company->id);

        $list = ToolCatalog::execute('my_activities', [], $member);
        $this->assertStringContainsString('Team Day', json_encode($list));

        $rsvp = ToolCatalog::execute('rsvp_activity', ['activity' => 'Team Day', 'rsvp' => 'attending', 'plus_ones' => 1], $member);
        $this->assertStringContainsStringIgnoringCase('Attending', $rsvp['summary']);
        $me = $a->participants()->where('user_id', $member->id)->first();
        $this->assertSame('Attending', $me->rsvp_status);
        $this->assertSame(1, (int) $me->plus_ones);
        $this->assertNotNull($me->ticket_hash);

        $detail = ToolCatalog::execute('my_activity', ['activity' => 'Team Day'], $member);
        $this->assertSame('Attending', $detail['data']['my_rsvp']['status']);
    }

    public function test_capacity_waitlist_and_promotion(): void
    {
        [$actor, $company] = $this->context();
        $m1 = $this->member($company, 'First');
        $m2 = $this->member($company, 'Second');
        $a = $this->published($actor, ['max_capacity' => 1]);

        // First attendee takes the only seat; second lands on the waitlist.
        $this->actingAs($m1);
        Session::put('current_company_id', $company->id);
        ToolCatalog::execute('rsvp_activity', ['activity' => 'Team Day', 'rsvp' => 'attending'], $m1);
        $this->actingAs($m2);
        ToolCatalog::execute('rsvp_activity', ['activity' => 'Team Day', 'rsvp' => 'attending'], $m2);
        $this->assertSame('Waitlisted', $a->participants()->where('user_id', $m2->id)->first()->rsvp_status);

        // Admin promotes when a seat frees — drop m1 off attending via override.
        $this->actingAs($actor);
        $res = $this->confirm('update_participant_rsvp', ['activity' => 'Team Day', 'employee' => 'First', 'rsvp' => 'declined'], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame('Attending', $a->participants()->where('user_id', $m2->id)->first()->rsvp_status);
    }

    public function test_check_in_flows_award_points(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company, 'Alice');
        $a = $this->published($actor);
        $p = $a->participants()->where('user_id', $member->id)->firstOrFail();

        // Ticket-code check-in.
        $res = $this->confirm('check_in_activity', ['activity' => 'Team Day', 'ticket' => $p->ticket_hash], $actor);
        $this->assertStringContainsStringIgnoringCase('checked in', $res['summary']);
        $this->assertSame('Present', $p->fresh()->attendance_status);

        // Re-check-in refused at the endpoint — the preview still issues, the
        // confirmed call is the one the server refuses.
        $again = $this->confirm('check_in_activity', ['activity' => 'Team Day', 'ticket' => $p->ticket_hash], $actor);
        $this->assertStringContainsStringIgnoringCase('Already', $again['summary']);

        $admin = $a->participants()->where('user_id', $actor->id)->first();
        $man = $this->confirm('manual_check_in_activity', ['activity' => 'Team Day', 'employee' => $actor->name], $actor);
        $this->assertStringContainsStringIgnoringCase('checked in', $man['summary']);
        $this->assertSame('Present', $admin->fresh()->attendance_status);
    }

    public function test_feedback_once_per_person(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company, 'Alice');
        $a = $this->activity($company, ['status' => 'Completed']);
        $a->participants()->create(['user_id' => $member->id, 'company_id' => $company->id, 'branch_id' => null, 'rsvp_status' => 'Attending']);

        // Not yet completed → refused before preview.
        $draft = $this->activity($company, ['title' => 'Still Draft']);
        $this->actingAs($member);
        Session::put('current_company_id', $company->id);
        $early = ToolCatalog::execute('submit_activity_feedback', ['activity' => 'Still Draft', 'rating' => 5], $member);
        $this->assertStringContainsStringIgnoringCase('completed', $early['summary']);

        $res = $this->confirm('submit_activity_feedback', ['activity' => 'Team Day', 'rating' => 4, 'comments' => 'Great day', 'anonymous' => true], $member);
        $this->assertStringContainsStringIgnoringCase('submitted', $res['summary']);
        $fb = $a->feedback()->firstOrFail();
        $this->assertSame(4, (int) $fb->rating);
        $this->assertTrue((bool) $fb->is_anonymous);

        $dupe = ToolCatalog::execute('submit_activity_feedback', ['activity' => 'Team Day', 'rating' => 3], $member);
        $this->assertStringContainsStringIgnoringCase('already', $dupe['summary']);
    }

    public function test_badge_crud_and_award(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company, 'Alice');
        $a = $this->published($actor);
        $p = $a->participants()->where('user_id', $member->id)->first();
        $p->update(['attendance_status' => 'Present']);

        $res = $this->confirm('create_activity_badge', ['name' => 'Team Spirit', 'description' => 'Showed up'], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $badge = ActivityBadge::firstOrFail();

        // Award everyone present — member only.
        $award = $this->confirm('award_activity_badge', ['activity' => 'Team Day', 'badge' => 'Team Spirit', 'points' => 50], $actor);
        $this->assertStringContainsStringIgnoringCase('1 participant', $award['summary']);
        $this->assertSame(1, ActivityUserBadge::count());
        $this->assertSame(50, (int) ActivityUserBadge::first()->engagement_points);

        // Idempotent — second award skips the already-awarded member.
        $again = $this->confirm('award_activity_badge', ['activity' => 'Team Day', 'badge' => 'Team Spirit'], $actor);
        $this->assertStringContainsString('0 participant', $again['summary']);
        $this->assertSame(1, ActivityUserBadge::count());

        // Member sees their own badges + points.
        $this->actingAs($member);
        Session::put('current_company_id', $company->id);
        $mine = ToolCatalog::execute('my_activity_badges', [], $member);
        $this->assertStringContainsString('Team Spirit', json_encode($mine));
        $this->assertSame(1, $mine['data']['badge_count']);
        $this->assertGreaterThanOrEqual(50, $mine['data']['total_points']);

        // Update + delete.
        $this->actingAs($actor);
        $this->confirm('update_activity_badge', ['badge' => 'Team Spirit', 'description' => 'New desc'], $actor);
        $this->assertSame('New desc', $badge->fresh()->description);
        $del = $this->confirm('delete_activity_badge', ['badge' => 'Team Spirit'], $actor);
        $this->assertSame(0, ActivityBadge::count());
        $this->assertSame(0, ActivityUserBadge::count()); // awards cascade with the badge
    }

    public function test_media_moderation(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->published($actor);
        $media = ActivityMedia::create([
            'activity_id' => $a->id, 'uploader_id' => $actor->id,
            'company_id' => $company->id, 'branch_id' => null,
            'media_type' => 'Image', 'file_url' => 'activity-media/test.png',
            'caption' => 'Group photo', 'is_approved' => false,
        ]);

        $list = ToolCatalog::execute('activity_media', ['activity' => 'Team Day'], $actor);
        $this->assertStringContainsString('awaiting moderation', json_encode($list));

        $res = $this->confirm('approve_activity_media', ['activity' => 'Team Day', 'media' => (string) $media->id], $actor);
        $this->assertStringContainsStringIgnoringCase('approved', $res['summary']);
        $this->assertTrue((bool) $media->fresh()->is_approved);

        $res = $this->confirm('delete_activity_media', ['activity' => 'Team Day', 'media' => (string) $media->id], $actor);
        $this->assertStringContainsStringIgnoringCase('deleted', $res['summary']);
        $this->assertSame(0, ActivityMedia::count());
    }

    public function test_cancel_and_delete_guards(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->published($actor);

        $res = $this->confirm('cancel_activity', ['activity' => 'Team Day'], $actor);
        $this->assertStringContainsStringIgnoringCase('cancelled', $res['summary']);
        $this->assertSame('Cancelled', $a->fresh()->status);

        // Cancelled can't be cancelled again; delete removes everything.
        $again = ToolCatalog::execute('cancel_activity', ['activity' => 'Team Day'], $actor);
        $this->assertStringContainsStringIgnoringCase('cannot', $again['summary']);
        $res = $this->confirm('delete_activity', ['activity' => 'Team Day'], $actor);
        $this->assertStringContainsStringIgnoringCase('deleted', $res['summary']);
        $this->assertSame(0, Activity::count());
        $this->assertSame(0, ActivityParticipant::count());
    }

    public function test_staff_reads_and_analytics(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->published($actor);

        $list = ToolCatalog::execute('activities', ['status' => 'published'], $actor);
        $this->assertStringContainsString('Team Day', json_encode($list));

        $get = ToolCatalog::execute('get_activity', ['activity' => 'Team Day'], $actor);
        $this->assertStringNotContainsString('ticket_hash', json_encode($get));
        $this->assertArrayHasKey('rsvp_counts', $get['data']);

        $roster = ToolCatalog::execute('activity_participants', ['activity' => 'Team Day'], $actor);
        $this->assertStringNotContainsString('ticket_hash', json_encode($roster));
        $this->assertStringContainsString('participant', $roster['summary']);

        $an = ToolCatalog::execute('activity_analytics', [], $actor);
        $this->assertArrayHasKey('by_category', $an['data']);

        $pol = ToolCatalog::execute('get_activity_policy', [], $actor);
        $this->assertArrayHasKey('rsvp', $pol['data']);
    }

    public function test_permission_gates(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company, 'Alice');

        // Self-service tools are open to every employee…
        $tools = collect(ToolCatalog::forUser($member))->pluck('name');
        $this->assertContains('my_activities', $tools);
        $this->assertContains('rsvp_activity', $tools);
        $this->assertContains('my_activity_badges', $tools);

        // …but staff tools are hidden without the grants.
        $this->assertNotContains('activities', $tools);
        $this->assertNotContains('create_activity', $tools);
        $this->assertNotContains('award_activity_badge', $tools);

        // Execute-side gate fails closed too.
        $a = $this->activity($company);
        $denied = ToolCatalog::execute('get_activity', ['activity' => 'Team Day'], $member);
        $this->assertArrayHasKey('error', $denied);
        $denied = ToolCatalog::execute('create_activity', ['title' => 'X', 'category' => 'social',
            'start' => now()->toDateTimeString(), 'end' => now()->addHour()->toDateTimeString()], $member);
        $this->assertArrayHasKey('error', $denied);
    }

    public function test_portal_hides_drafts_and_financials(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company, 'Alice');
        // A draft — invisible to the portal even with a participant row.
        $draft = $this->activity($company, ['budget' => 999]);
        $draft->participants()->create(['user_id' => $member->id, 'company_id' => $company->id, 'branch_id' => null, 'rsvp_status' => 'Interested']);

        $this->actingAs($member);
        Session::put('current_company_id', $company->id);
        $list = ToolCatalog::execute('my_activities', [], $member);
        $this->assertStringNotContainsString('Team Day', json_encode($list));

        // A published one with a budget — the non-organizer never sees money.
        $pub = $this->activity($company, ['title' => 'Gala', 'status' => 'Published', 'budget' => 500]);
        $pub->participants()->create(['user_id' => $member->id, 'company_id' => $company->id, 'branch_id' => null, 'rsvp_status' => 'Interested']);
        $detail = ToolCatalog::execute('my_activity', ['activity' => 'Gala'], $member);
        $this->assertNull($detail['data']['budget']);
    }
}
