<?php

namespace Modules\Assistant\Tests\Feature;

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
use Modules\Crm\Models\CrmFollowup;
use Modules\Crm\Models\CrmProposal;
use Modules\Crm\Models\CrmProposalTemplate;
use Tests\TestCase;

/**
 * CRM reads — dashboard, contacts, follow-ups, proposals, campaigns +
 * analytics, the three reports and the metadata picklists, all replayed
 * through the real controllers. Responses must be plain English — no
 * raw codes, column names or table names.
 */
class AssistantCrmReadToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Company $company;

    private const READ_TOOLS = [
        'crm_dashboard', 'crm_contacts', 'crm_contact', 'crm_followups',
        'crm_proposals', 'crm_proposal', 'crm_campaigns', 'crm_campaign',
        'crm_metadata',
    ];

    private const REPORT_TOOLS = [
        'crm_followup_matrix', 'crm_conversion_report', 'crm_pipeline_report',
    ];

    private const BANNED = [
        'contact_id', 'source_id', 'life_stage_id', 'assigned_to', 'company_id',
        'branch_id', 'created_by', 'campaign_id', 'category_id', 'sale_id',
        'template_id', 'proforma_id', 'contact_status', 'lead_followup',
        'customer_followup', 'invoice_followup', 'campaign_type', 'target_type',
        'delivery_status', 'recipient_address', 'unsubscribe_token', 'pii_hash',
        'anonymized_at', 'start_datetime', 'end_datetime', 'sent_at',
        'scheduled_at', 'grand_total', 'display_order', 'marketing_opt_in',
        'is_recurring', 'recurrence_interval', 'target_filter', 'sale_date',
        'payment_status', 'crm_leads_and_customers', 'crm_campaign_logs',
        'crm_sources', 'crm_life_stages', 'crm_followup_categories',
        'crm_proposal_templates', 'first_name', 'last_name', 'balance_due',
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

    private function source(string $name = 'Referral'): int
    {
        return (int) \Modules\Crm\Models\CrmSource::where('name', $name)->value('id');
    }

    private function stage(string $name = 'New'): int
    {
        return (int) \Modules\Crm\Models\CrmLifeStage::where('name', $name)->value('id');
    }

    private function contact(array $over = []): CrmContact
    {
        return CrmContact::create(array_merge([
            'company_id' => $this->company->id,
            'type' => 'lead',
            'contact_status' => 'active',
            'first_name' => 'Amina',
            'last_name' => 'Yusuf',
            'email' => 'amina@example.com',
            'mobile' => '+255700000001',
            'source_id' => $this->source(),
            'life_stage_id' => $this->stage(),
            'assigned_to' => $this->actor->id,
            'created_by' => $this->actor->id,
            'marketing_opt_in' => true,
        ], $over));
    }

    private function followup(CrmContact $c, array $over = []): CrmFollowup
    {
        return CrmFollowup::create(array_merge([
            'company_id' => $this->company->id,
            'contact_id' => $c->id,
            'category_id' => \Modules\Crm\Models\CrmFollowupCategory::where('name', 'Phone Call')->value('id'),
            'title' => 'Call about pricing',
            'start_datetime' => now()->addHour(),
            'status' => 'scheduled',
            'type' => 'lead_followup',
            'assigned_to' => $this->actor->id,
            'created_by' => $this->actor->id,
        ], $over));
    }

    /** Whole-payload English sweep — raw codes/columns/tables must never surface. */
    private function assertEnglish(array $result): void
    {
        $flat = strtolower(json_encode($result));
        foreach (self::BANNED as $token) {
            $this->assertStringNotContainsString($token, $flat, "banned token '{$token}' leaked");
        }
    }

    public function test_registered_and_fail_closed(): void
    {
        [$actor] = $this->context();

        $adminNames = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (self::READ_TOOLS + self::REPORT_TOOLS as $tool) {
            $this->assertContains($tool, $adminNames, "{$tool} missing for admin");
        }

        $viewer = $this->scopedUser(['crm.view']);
        $reporter = $this->scopedUser(['crm.reports.view']);
        $nothing = $this->scopedUser(['dashboard.view']);
        $viewerNames = collect(ToolCatalog::forUser($viewer))->pluck('name');
        $reporterNames = collect(ToolCatalog::forUser($reporter))->pluck('name');
        $nothingNames = collect(ToolCatalog::forUser($nothing))->pluck('name');

        foreach (self::READ_TOOLS as $tool) {
            $this->assertContains($tool, $viewerNames, "{$tool} should be visible to crm.view");
            $this->assertNotContains($tool, $nothingNames, "{$tool} leaked to a user without crm.view");
        }
        foreach (self::REPORT_TOOLS as $tool) {
            $this->assertContains($tool, $reporterNames, "{$tool} should be visible to crm.reports.view");
            $this->assertNotContains($tool, $viewerNames, "{$tool} needs crm.reports.view, not just crm.view");
        }

        $res = $this->execAs('crm_contacts', [], $nothing);
        $this->assertStringContainsStringIgnoringCase('permission', $res['summary'] ?? json_encode($res));
    }

    public function test_dashboard(): void
    {
        [$actor] = $this->context();
        $c = $this->contact();
        $this->contact(['type' => 'customer', 'first_name' => 'Bob', 'company_name' => 'Bob Traders', 'contact_status' => 'converted', 'converted_at' => now()]);
        $this->followup($c);
        $this->followup($c, ['status' => 'overdue', 'title' => 'Chase quote', 'start_datetime' => now()->subDay()]);

        $res = $this->execAs('crm_dashboard', [], $actor);
        $this->assertStringContainsStringIgnoringCase('pipeline', $res['summary']);
        $this->assertSame(1, $res['data']['open leads']);
        $this->assertSame(1, $res['data']['customers']);
        $this->assertSame(1, $res['data']['converted this month']);
        $this->assertSame(1, $res['data']['overdue follow-ups']);
        $this->assertNotEmpty($res['table']['rows']);
        $this->assertEnglish($res);
    }

    public function test_contacts_list_and_card(): void
    {
        [$actor] = $this->context();
        $c = $this->contact();
        $this->contact(['first_name' => 'Zed', 'last_name' => 'Kim', 'type' => 'customer', 'email' => 'zed@x.com', 'mobile' => '+255799']);
        $this->followup($c);
        $template = CrmProposalTemplate::create(['company_id' => $this->company->id, 'subject' => 'Standard offer', 'body' => 'Dear {name}', 'created_by' => $actor->id]);
        CrmProposal::create(['company_id' => $this->company->id, 'contact_id' => $c->id, 'template_id' => $template->id, 'subject' => 'Pricing for Amina', 'body' => 'Hello Amina…', 'status' => 'draft', 'created_by' => $actor->id]);

        $res = $this->execAs('crm_contacts', [], $actor);
        $this->assertStringContainsString('2 of 2 contact', $res['summary']);
        $names = collect($res['data'])->pluck('name')->all();
        $this->assertContains('Amina Yusuf', $names);
        $row = collect($res['data'])->firstWhere('name', 'Amina Yusuf');
        $this->assertSame('lead', $row['type']);
        $this->assertSame('Referral', $row['source']);
        $this->assertSame('New', $row['stage']);
        $this->assertSame('Alice Admin', $row['assigned']);
        $this->assertEnglish($res);

        // Filters land on the real endpoint.
        $res = $this->execAs('crm_contacts', ['type' => 'customer'], $actor);
        $this->assertSame(1, count($res['data']));
        $res = $this->execAs('crm_contacts', ['search' => 'amina'], $actor);
        $this->assertSame(1, count($res['data']));
        $res = $this->execAs('crm_contacts', ['stage' => 'Qualified'], $actor);
        $this->assertStringContainsString('No contacts match', $res['summary']);
        $res = $this->execAs('crm_contacts', ['type' => 'bogus'], $actor);
        $this->assertStringContainsStringIgnoringCase('unknown', $res['summary']);

        // The card — profile, activity, linked documents.
        $res = $this->execAs('crm_contact', ['contact' => 'Amina'], $actor);
        $card = $res['data'];
        $this->assertSame('Amina Yusuf', $card['name']);
        $this->assertSame('amina@example.com', $card['email']);
        $this->assertSame('lead', $card['type']);
        $this->assertSame('yes', $card['marketing opt-in']);
        $this->assertSame('Alice Admin', $card['assigned to']);
        $this->assertCount(1, $card['recent follow-ups']);
        $this->assertSame('Call about pricing', $card['recent follow-ups'][0]['title']);
        $this->assertSame('lead follow-up', $card['recent follow-ups'][0]['type']);
        $this->assertCount(1, $card['proposals']);
        $this->assertSame('Pricing for Amina', $card['proposals'][0]['subject']);
        $this->assertEnglish($res);

        // Company isolation — a foreign-tenant contact never resolves.
        $other = Company::create(['name' => 'Other Co', 'is_active' => true]);
        // insert() bypasses the tenant-drift normalizer, which would stamp
        // the context company_id onto any cross-tenant fixture.
        CrmContact::insert([
            'company_id' => $other->id, 'type' => 'lead', 'contact_status' => 'active',
            'first_name' => 'Amina', 'last_name' => 'Foreign', 'created_by' => $actor->id,
        ]);
        $res = $this->execAs('crm_contact', ['contact' => 'Foreign'], $actor);
        $this->assertStringContainsString('No contact matching', $res['summary']);
    }

    public function test_view_all_tier(): void
    {
        [$actor] = $this->context();
        $this->contact(); // assigned to actor
        $outsider = $this->scopedUser(['crm.view']);
        $this->contact(['first_name' => 'Mine', 'last_name' => 'Own', 'email' => 'mine@x.com', 'mobile' => '+255711', 'assigned_to' => $outsider->id, 'created_by' => $outsider->id]);

        $all = $this->execAs('crm_contacts', [], $actor); // admin = view_all
        $this->assertSame(2, count($all['data']));

        $slice = $this->execAs('crm_contacts', [], $outsider);
        $this->assertSame(1, count($slice['data']));
        $this->assertSame('Mine Own', $slice['data'][0]['name']);

        // The dashboard slices the same way.
        $res = $this->execAs('crm_dashboard', [], $outsider);
        $this->assertSame(1, $res['data']['open leads']);
    }

    public function test_followups(): void
    {
        [$actor] = $this->context();
        $c = $this->contact();
        $this->followup($c);
        $this->followup($c, ['title' => 'Overdue chase', 'status' => 'overdue', 'type' => 'customer_followup', 'start_datetime' => now()->subDay()]);

        $res = $this->execAs('crm_followups', [], $actor);
        $this->assertStringContainsString('2 of 2 follow-up', $res['summary']);
        $titles = collect($res['data'])->pluck('title')->all();
        $this->assertContains('Overdue chase', $titles);
        $row = collect($res['data'])->firstWhere('title', 'Overdue chase');
        $this->assertSame('customer follow-up', $row['type']);
        $this->assertSame('overdue', $row['status']);
        $this->assertSame('Amina Yusuf', $row['contact']);
        $this->assertSame('Phone Call', $row['category']);
        $this->assertEnglish($res);

        $res = $this->execAs('crm_followups', ['status' => 'overdue'], $actor);
        $this->assertSame(1, count($res['data']));
        $res = $this->execAs('crm_followups', ['type' => 'invoice'], $actor);
        $this->assertStringContainsString('No follow-ups match', $res['summary']);
        $res = $this->execAs('crm_followups', ['contact' => 'Amina'], $actor);
        $this->assertSame(2, count($res['data']));
        $res = $this->execAs('crm_followups', ['status' => 'bogus'], $actor);
        $this->assertStringContainsStringIgnoringCase('unknown', $res['summary']);
    }

    public function test_proposals(): void
    {
        [$actor] = $this->context();
        $c = $this->contact();
        $template = CrmProposalTemplate::create(['company_id' => $this->company->id, 'subject' => 'Standard offer', 'body' => 'Dear {name}', 'created_by' => $actor->id]);
        $p = CrmProposal::create(['company_id' => $this->company->id, 'contact_id' => $c->id, 'template_id' => $template->id, 'subject' => 'Pricing for Amina', 'body' => 'Hello Amina, here is the offer.', 'status' => 'sent', 'sent_at' => now()->subDay(), 'created_by' => $actor->id]);
        CrmProposal::create(['company_id' => $this->company->id, 'contact_id' => $c->id, 'subject' => 'Draft note', 'body' => 'wip', 'status' => 'draft', 'created_by' => $actor->id]);

        $res = $this->execAs('crm_proposals', [], $actor);
        $this->assertStringContainsString('2 of 2 proposal', $res['summary']);
        $row = collect($res['data'])->firstWhere('subject', 'Pricing for Amina');
        $this->assertSame('sent', $row['status']);
        $this->assertSame('Amina Yusuf', $row['contact']);
        $this->assertEnglish($res);

        $res = $this->execAs('crm_proposals', ['status' => 'draft'], $actor);
        $this->assertSame(1, count($res['data']));

        $res = $this->execAs('crm_proposal', ['proposal' => 'Pricing for Amina'], $actor);
        $card = $res['data'];
        $this->assertSame('Pricing for Amina', $card['subject']);
        $this->assertSame('Amina Yusuf', $card['contact']);
        $this->assertSame('sent', $card['state']);
        $this->assertSame('Standard offer', $card['template']);
        $this->assertSame('Alice Admin', $card['created by']);
        $this->assertStringContainsString('Hello Amina', $card['body']);
        $this->assertEnglish($res);
    }

    public function test_campaigns_and_analytics(): void
    {
        [$actor] = $this->context();
        $c = $this->contact();
        $campaign = CrmCampaign::create([
            'company_id' => $this->company->id, 'name' => 'June promo',
            'campaign_type' => 'email', 'target_type' => 'all_leads',
            'subject' => 'Big sale', 'message_body' => 'Come in now',
            'status' => 'completed', 'created_by' => $actor->id,
        ]);
        CrmCampaignLog::create(['company_id' => $this->company->id, 'campaign_id' => $campaign->id, 'contact_id' => $c->id, 'recipient_address' => 'amina@example.com', 'delivery_status' => 'sent', 'sent_at' => now()]);
        CrmCampaignLog::create(['company_id' => $this->company->id, 'campaign_id' => $campaign->id, 'contact_id' => $c->id, 'recipient_address' => 'amina@example.com', 'delivery_status' => 'failed', 'error_message' => 'mailbox full']);

        $res = $this->execAs('crm_campaigns', [], $actor);
        $this->assertStringContainsString('1 of 1 campaign', $res['summary']);
        $row = $res['data'][0];
        $this->assertSame('June promo', $row['name']);
        $this->assertSame('email', $row['channel']);
        $this->assertSame('all leads', $row['audience']);
        $this->assertSame(2, $row['recipients']);
        $this->assertSame(1, $row['sent']);
        $this->assertSame(1, $row['failed']);
        $this->assertEnglish($res);

        $res = $this->execAs('crm_campaign', ['campaign' => 'June'], $actor);
        $card = $res['data'];
        $this->assertSame('June promo', $card['name']);
        $this->assertStringContainsString('sent 1', $card['delivery']);
        $this->assertStringContainsString('failed 1', $card['delivery']);
        $this->assertCount(2, $card['recent deliveries']);
        $this->assertSame('Amina Yusuf', $card['recent deliveries'][0]['contact']);
        // Recipient addresses and raw delivery codes never surface.
        $this->assertEnglish($res);
    }

    public function test_reports(): void
    {
        [$actor] = $this->context();
        $reporter = $this->scopedUser(['crm.reports.view']);
        $c = $this->contact();
        $this->contact(['type' => 'customer', 'first_name' => 'Zed', 'email' => 'z@x.com', 'mobile' => '+255798', 'contact_status' => 'converted', 'converted_at' => now()]);
        $this->followup($c);
        $this->followup($c, ['status' => 'completed', 'title' => 'Done call']);

        $res = $this->execAs('crm_followup_matrix', [], $reporter);
        $row = collect($res['data'])->firstWhere('user', 'Alice Admin');
        $this->assertSame(2, $row['total']);
        $this->assertSame(1, $row['completed']);
        $this->assertSame(1, $row['scheduled']);
        $this->assertStringContainsStringIgnoringCase('follow-up matrix', $res['summary']);
        $this->assertEnglish($res);

        $res = $this->execAs('crm_conversion_report', [], $reporter);
        $row = collect($res['data'])->firstWhere('source', 'Referral');
        $this->assertSame(2, $row['contacts']);
        $this->assertSame(1, $row['converted']);
        $this->assertSame('50.0%', $row['conversion rate']);
        $this->assertEnglish($res);

        $res = $this->execAs('crm_pipeline_report', [], $reporter);
        $row = collect($res['data'])->firstWhere('stage', 'New');
        $this->assertSame(1, $row['open deals']);
        $this->assertStringContainsString('Pipeline funnel', $res['summary']);
        $this->assertEnglish($res);

        // A viewer without the reports grant is refused.
        $viewer = $this->scopedUser(['crm.view']);
        $res = $this->execAs('crm_pipeline_report', [], $viewer);
        $this->assertStringContainsStringIgnoringCase('permission', $res['summary'] ?? json_encode($res));
    }

    public function test_metadata(): void
    {
        [$actor] = $this->context();
        $c = $this->contact();
        $this->followup($c);

        $res = $this->execAs('crm_metadata', [], $actor);
        $this->assertArrayHasKey('lead sources', $res['data']);
        $this->assertArrayHasKey('pipeline stages', $res['data']);
        $this->assertArrayHasKey('follow-up categories', $res['data']);
        $this->assertArrayHasKey('team members', $res['data']);
        $this->assertContains('Alice Admin', collect($res['data']['team members'])->pluck('name')->all());
        $src = collect($res['data']['lead sources'])->firstWhere('source', 'Referral');
        $this->assertSame(1, $src['contacts']);
        $stg = collect($res['data']['pipeline stages'])->firstWhere('stage', 'New');
        $this->assertSame(1, $stg['open deals']);
        $cat = collect($res['data']['follow-up categories'])->firstWhere('category', 'Phone Call');
        $this->assertSame(1, $cat['follow-ups']);
        $this->assertEnglish($res);

        $res = $this->execAs('crm_metadata', ['section' => 'sources'], $actor);
        $this->assertArrayHasKey('lead sources', $res['data']);
        $this->assertArrayNotHasKey('pipeline stages', $res['data']);
        $res = $this->execAs('crm_metadata', ['section' => 'bogus'], $actor);
        $this->assertStringContainsStringIgnoringCase('unknown section', $res['summary']);
    }
}
