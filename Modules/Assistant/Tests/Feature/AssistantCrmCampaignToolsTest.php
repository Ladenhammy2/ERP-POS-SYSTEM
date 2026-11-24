<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Modules\Crm\Database\Seeders\CrmSeeder;
use Modules\Crm\Models\CrmCampaign;
use Modules\Crm\Models\CrmCampaignLog;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmSource;
use Modules\Crm\Models\CrmLifeStage;
use Tests\TestCase;

/**
 * Campaign workflow — draft/schedule creation, edit, the blunt launch
 * preview (real messages to real people), cancel and delete. Every
 * write previews first (records nothing) and needs a one-time
 * confirm_token; branch-scoped users are refused company-wide.
 * Responses stay plain English — no raw codes or column names.
 */
class AssistantCrmCampaignToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Company $company;

    private const WRITE_TOOLS = [
        'create_crm_campaign', 'update_crm_campaign', 'launch_crm_campaign',
        'cancel_crm_campaign', 'delete_crm_campaign',
    ];

    private const BANNED = [
        'campaign_id', 'campaign_type', 'target_type', 'target_filter',
        'delivery_status', 'recipient_address', 'scheduled_at', 'message_body',
        'marketing_opt_in', 'unsubscribe_token', 'unsubscribed_at', 'pii_hash',
        'contact_id', 'source_id', 'life_stage_id', 'company_id', 'created_by',
        'crm_campaigns', 'crm_campaign_logs', 'all_leads', 'all_customers',
        'source_wise', 'life_stage_wise', 'custom_group',
    ];

    private function context(): array
    {
        $this->company = Company::create(['name' => 'Home Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        Session::put('current_company_id', $this->company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        CrmSeeder::seedPermissions();
        CrmSeeder::seedForCompany($this->company->id);
        $this->actor = User::factory()->create(['role' => 'admin', 'status' => 'active', 'name' => 'Alice Admin']);
        $this->actor->companies()->attach($this->company);
        $this->actingAs($this->actor);
        return [$this->actor, $this->company];
    }

    private function scopedUser(array $codes): User
    {
        $role = Role::create(['name' => 'Scoped ' . uniqid(), 'code' => 'scoped-' . uniqid(), 'status' => 'active', 'company_id' => $this->company->id]);
        foreach ($codes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($this->company);
        return $user;
    }

    private function execAs(string $tool, array $args, User $user): array
    {
        $this->actingAs($user);
        return ToolCatalog::execute($tool, $args, $user);
    }

    private function confirmed(string $tool, array $args, User $user): array
    {
        $preview = $this->execAs($tool, $args, $user);
        $this->assertArrayHasKey('confirm_token', $preview, "expected a preview from {$tool}: " . ($preview['summary'] ?? 'no summary'));
        return $this->execAs($tool, $args + ['confirm_token' => $preview['confirm_token']], $user);
    }

    private function contact(array $over = []): CrmContact
    {
        static $n = 0;
        $n++;
        return CrmContact::create(array_merge([
            'company_id' => $this->company->id,
            'type' => 'lead',
            'contact_status' => 'active',
            'first_name' => 'Lead',
            'last_name' => "Number{$n}",
            'email' => "lead{$n}@example.com",
            'mobile' => "+2557000000{$n}",
            'marketing_opt_in' => true,
            'assigned_to' => $this->actor->id,
            'created_by' => $this->actor->id,
        ], $over));
    }

    private function campaign(array $over = []): CrmCampaign
    {
        return CrmCampaign::create(array_merge([
            'company_id' => $this->company->id,
            'name' => 'March offer',
            'campaign_type' => 'email',
            'target_type' => 'all_leads',
            'target_filter' => [],
            'subject' => 'March prices',
            'message_body' => 'Our March list is out.',
            'status' => 'draft',
            'created_by' => $this->actor->id,
        ], $over));
    }

    private function assertEnglish(array $result): void
    {
        $flat = strtolower(json_encode($result));
        foreach (self::BANNED as $token) {
            $this->assertStringNotContainsString($token, $flat, "banned token '{$token}' leaked");
        }
    }

    public function test_registered_and_permission_matrix(): void
    {
        [$actor] = $this->context();
        $manager = $this->scopedUser(['crm.campaigns.manage']);
        $viewer = $this->scopedUser(['crm.view']);

        $names = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (self::WRITE_TOOLS as $tool) {
            $this->assertContains($tool, $names, "{$tool} missing for admin");
        }
        $mNames = collect(ToolCatalog::forUser($manager))->pluck('name');
        foreach (self::WRITE_TOOLS as $tool) {
            $this->assertContains($tool, $mNames, "{$tool} missing for crm.campaigns.manage");
        }
        $vNames = collect(ToolCatalog::forUser($viewer))->pluck('name');
        foreach (self::WRITE_TOOLS as $tool) {
            $this->assertNotContains($tool, $vNames, "{$tool} leaked to read-only tier");
        }
    }

    public function test_create_draft_preview_then_confirm(): void
    {
        [$actor] = $this->context();
        $this->contact(); $this->contact();
        $this->contact(['marketing_opt_in' => false]); // opted out — skipped

        $preview = $this->execAs('create_crm_campaign', [
            'name' => 'March offer', 'channel' => 'email', 'audience' => 'all leads',
            'subject' => 'March prices', 'message' => 'Our March list is out.',
        ], $actor);
        $this->assertSame(0, CrmCampaign::count(), 'preview must not write');
        $this->assertStringContainsString('all leads', $preview['summary']);
        $this->assertStringContainsString('~2 opted-in recipients', $preview['summary']);
        $this->assertStringContainsString('stays a draft', $preview['summary']);
        $this->assertEnglish($preview);

        $res = $this->execAs('create_crm_campaign', [
            'name' => 'March offer', 'channel' => 'email', 'audience' => 'all leads',
            'subject' => 'March prices', 'message' => 'Our March list is out.',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame(1, CrmCampaign::count());
        $c = CrmCampaign::first();
        $this->assertSame('draft', $c->status);
        $this->assertSame('email', $c->campaign_type);
        $this->assertSame('all_leads', $c->target_type);
        $this->assertSame(0, CrmCampaignLog::count(), 'draft queues nothing');
        $this->assertEnglish($res);
    }

    public function test_audience_mapping(): void
    {
        [$actor] = $this->context();
        $source = CrmSource::where('company_id', $this->company->id)->first();
        $stage = CrmLifeStage::where('company_id', $this->company->id)->first();
        $c1 = $this->contact();

        $res = $this->confirmed('create_crm_campaign', [
            'name' => 'Source blast', 'channel' => 'sms', 'audience' => 'by source',
            'sources' => $source->name, 'message' => 'Text me back',
        ], $actor);
        $c = CrmCampaign::where('name', 'Source blast')->first();
        $this->assertSame('source_wise', $c->target_type);
        $this->assertSame([$source->id], $c->target_filter['source_ids']);
        $this->assertSame('sms', $c->campaign_type);

        $res = $this->confirmed('create_crm_campaign', [
            'name' => 'Stage blast', 'channel' => 'email', 'audience' => 'by stage',
            'stages' => $stage->name, 'subject' => 'Hi', 'message' => 'Body',
        ], $actor);
        $c = CrmCampaign::where('name', 'Stage blast')->first();
        $this->assertSame('life_stage_wise', $c->target_type);
        $this->assertSame([$stage->id], $c->target_filter['life_stage_ids']);

        $res = $this->confirmed('create_crm_campaign', [
            'name' => 'Picked blast', 'channel' => 'email', 'audience' => 'picked contacts',
            'contacts' => $c1->last_name, 'subject' => 'Hi', 'message' => 'Body',
        ], $actor);
        $c = CrmCampaign::where('name', 'Picked blast')->first();
        $this->assertSame('custom_group', $c->target_type);
        $this->assertCount(1, $c->target_filter['contact_ids']);
        $this->assertEnglish($res);
    }

    public function test_launch_now_queues_only_opted_in(): void
    {
        [$actor] = $this->context();
        $this->contact();                                    // opted in, email
        $this->contact(['marketing_opt_in' => false]);       // opted out — skipped
        $this->contact(['unsubscribed_at' => now()]);        // unsubscribed — skipped
        $this->contact(['contact_status' => 'inactive']);    // inactive — skipped
        $this->contact(['email' => null]);                   // no address — skipped

        $preview = $this->execAs('create_crm_campaign', [
            'name' => 'Blast', 'channel' => 'email', 'audience' => 'all leads',
            'subject' => 'Hi', 'message' => 'Body', 'launch now' => true,
        ], $actor);
        $this->assertStringContainsString('STARTS SENDING to real people', $preview['summary']);
        $this->assertStringContainsString('~1 opted-in recipients', $preview['summary']);
        $this->assertEnglish($preview);

        $res = $this->execAs('create_crm_campaign', [
            'name' => 'Blast', 'channel' => 'email', 'audience' => 'all leads',
            'subject' => 'Hi', 'message' => 'Body', 'launch now' => true,
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $c = CrmCampaign::where('name', 'Blast')->first();
        $this->assertSame('processing', $c->status);
        $this->assertSame(1, CrmCampaignLog::where('campaign_id', $c->id)->count(), 'only the opted-in contact is queued');
        $this->assertStringContainsString('1 messages queued', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_create_scheduled(): void
    {
        [$actor] = $this->context();
        $this->contact();
        $when = now()->addDay()->format('Y-m-d H:i');

        $preview = $this->execAs('create_crm_campaign', [
            'name' => 'Timed blast', 'channel' => 'email', 'audience' => 'all leads',
            'subject' => 'Hi', 'message' => 'Body', 'scheduled for' => $when,
        ], $actor);
        $this->assertStringContainsString('scheduled to go out at', $preview['summary']);
        $this->assertStringContainsString($when, $preview['summary']);

        $res = $this->execAs('create_crm_campaign', [
            'name' => 'Timed blast', 'channel' => 'email', 'audience' => 'all leads',
            'subject' => 'Hi', 'message' => 'Body', 'scheduled for' => $when,
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $c = CrmCampaign::where('name', 'Timed blast')->first();
        $this->assertSame('scheduled', $c->status);
        $this->assertSame(1, CrmCampaignLog::where('campaign_id', $c->id)->where('delivery_status', 'pending')->count(), 'armed campaigns pre-queue the audience');
    }

    public function test_launch_blunt_preview(): void
    {
        [$actor] = $this->context();
        $this->contact(); $this->contact();
        $campaign = $this->campaign();

        $preview = $this->execAs('launch_crm_campaign', ['campaign' => 'March offer'], $actor);
        $this->assertStringContainsString('REAL emails', $preview['summary']);
        $this->assertStringContainsString('~2 opted-in contacts', $preview['summary']);
        $this->assertStringContainsString('opted in', $preview['summary']);
        $this->assertSame('draft', $campaign->fresh()->status, 'preview must not launch');
        $this->assertEnglish($preview);

        $res = $this->execAs('launch_crm_campaign', [
            'campaign' => 'March offer', 'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame('processing', $campaign->fresh()->status);
        $this->assertSame(2, CrmCampaignLog::where('campaign_id', $campaign->id)->where('delivery_status', 'pending')->count());
        $this->assertStringContainsString('send queue', $res['summary']);
        $this->assertEnglish($res);

        // Already-launched refuses.
        $res = $this->execAs('launch_crm_campaign', ['campaign' => 'March offer'], $actor);
        $this->assertStringContainsString('already launched', $res['summary']);
    }

    public function test_update_cancel_delete(): void
    {
        [$actor] = $this->context();
        $this->contact();
        $draft = $this->campaign();

        // Update a draft.
        $res = $this->confirmed('update_crm_campaign', [
            'campaign' => 'March offer', 'subject' => 'New subject',
        ], $this->actor);
        $this->assertSame('New subject', $draft->fresh()->subject);
        $this->assertEnglish($res);
        $preview = $this->execAs('update_crm_campaign', ['campaign' => 'March offer', 'name' => 'April offer'], $actor);
        $this->assertStringContainsString('name → April offer', $preview['summary']);
        $this->assertSame('March offer', $draft->fresh()->name, 'preview must not write');

        // A scheduled campaign with a pending queue — cancel pulls it back.
        $campaign = $this->campaign(['name' => 'Timed one', 'status' => 'scheduled', 'scheduled_at' => now()->addDay()]);
        \Modules\Crm\Models\CrmCampaignLog::create([
            'company_id' => $this->company->id, 'campaign_id' => $campaign->id,
            'contact_id' => CrmContact::first()->id, 'recipient_address' => 'x@x.com',
            'delivery_status' => 'pending',
        ]);
        $preview = $this->execAs('cancel_crm_campaign', ['campaign' => 'Timed one'], $actor);
        $this->assertStringContainsString('back to draft', $preview['summary']);
        $this->assertStringContainsString('1 queued', $preview['summary']);
        $res = $this->execAs('cancel_crm_campaign', ['campaign' => 'Timed one', 'confirm_token' => $preview['confirm_token']], $actor);
        $this->assertSame('draft', $campaign->fresh()->status);
        $this->assertSame(0, CrmCampaignLog::where('delivery_status', 'pending')->count(), 'pending queue discarded');

        // Delete — draft only.
        $res = $this->confirmed('delete_crm_campaign', ['campaign' => 'Timed one'], $actor);
        $this->assertNull($campaign->fresh());
        $this->assertStringContainsString('deleted', $res['summary']);
    }

    public function test_non_draft_delete_and_non_scheduled_cancel_refuse(): void
    {
        [$actor] = $this->context();
        $this->campaign(['status' => 'completed']);
        $this->campaign(['name' => 'Live one', 'status' => 'processing']);

        $res = $this->execAs('delete_crm_campaign', ['campaign' => 'March offer'], $actor);
        $this->assertStringContainsString('only drafts can be deleted', $res['summary']);
        $this->assertStringContainsString('delivery record', $res['summary']);

        $res = $this->execAs('cancel_crm_campaign', ['campaign' => 'Live one'], $actor);
        $this->assertStringContainsString('only scheduled campaigns can be cancelled', $res['summary']);

        $res = $this->execAs('update_crm_campaign', ['campaign' => 'Live one', 'subject' => 'X'], $actor);
        $this->assertStringContainsString('only drafts and scheduled campaigns can be edited', $res['summary']);
    }

    public function test_branch_scoped_users_refused(): void
    {
        [$actor, $company] = $this->context();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'is_active' => true]);
        $restricted = $this->scopedUser(['crm.campaigns.manage']);
        $restricted->branches()->attach($branch->id);

        $res = $this->execAs('create_crm_campaign', [
            'name' => 'X', 'channel' => 'email', 'audience' => 'all leads',
            'subject' => 'Y', 'message' => 'Z',
        ], $restricted);
        $this->assertStringContainsString('company-wide', $res['summary']);
        $this->assertSame(0, CrmCampaign::count());

        $campaign = $this->campaign();
        $res = $this->execAs('launch_crm_campaign', ['campaign' => 'March offer'], $restricted);
        $this->assertStringContainsString('company-wide', $res['summary']);
        $this->assertSame('draft', $campaign->fresh()->status);
    }

    public function test_validation_in_english(): void
    {
        [$actor] = $this->context();
        $this->contact();

        $res = $this->execAs('create_crm_campaign', ['channel' => 'email', 'audience' => 'all leads', 'subject' => 'x', 'message' => 'y'], $actor);
        $this->assertStringContainsString('needs a name', $res['summary']);
        $res = $this->execAs('create_crm_campaign', ['name' => 'x', 'channel' => 'pigeon', 'audience' => 'all leads', 'subject' => 'x', 'message' => 'y'], $actor);
        $this->assertStringContainsStringIgnoringCase('unknown channel', $res['summary']);
        $res = $this->execAs('create_crm_campaign', ['name' => 'x', 'channel' => 'email', 'audience' => 'everyone ever', 'subject' => 'x', 'message' => 'y'], $actor);
        $this->assertStringContainsStringIgnoringCase('unknown audience', $res['summary']);
        $res = $this->execAs('create_crm_campaign', ['name' => 'x', 'channel' => 'email', 'audience' => 'all leads', 'message' => 'y'], $actor);
        $this->assertStringContainsString('need a subject', $res['summary']);
        $res = $this->execAs('create_crm_campaign', ['name' => 'x', 'channel' => 'email', 'audience' => 'by source', 'subject' => 'x', 'message' => 'y'], $actor);
        $this->assertStringContainsString('Which sources', $res['summary']);
        $this->assertSame(0, CrmCampaign::count());
        $this->assertEnglish($res);
    }
}
