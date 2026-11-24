<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Modules\Crm\Database\Seeders\CrmSeeder;
use Modules\Crm\Jobs\SendProposalEmail;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmFollowup;
use Modules\Crm\Models\CrmProposal;
use Modules\Crm\Models\CrmProposalTemplate;
use Tests\TestCase;

/**
 * Proposal workflow — draft create/update/status/delete and the real
 * email send. Every write previews first (records nothing) and needs a
 * one-time confirm_token; the send is blunt about emailing the contact
 * for real. Responses stay plain English.
 */
class AssistantCrmProposalToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Company $company;

    private const WRITE_TOOLS = [
        'create_crm_proposal', 'update_crm_proposal', 'update_crm_proposal_status',
        'send_crm_proposal', 'delete_crm_proposal',
    ];

    private const BANNED = [
        'proposal_id', 'contact_id', 'template_id', 'proforma_id', 'sent_at',
        'recipient_confirmed', 'update_life_stage', 'target_life_stage_id',
        'company_id', 'branch_id', 'created_by', 'crm_proposals',
        'crm_proposal_templates', 'crm_leads_and_customers', 'first_name',
        'last_name', 'company_name', 'life_stage',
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
        return CrmContact::create(array_merge([
            'company_id' => $this->company->id,
            'type' => 'lead',
            'contact_status' => 'active',
            'first_name' => 'Amina',
            'last_name' => 'Yusuf',
            'email' => 'amina@example.com',
            'assigned_to' => $this->actor->id,
            'created_by' => $this->actor->id,
        ], $over));
    }

    private function proposal(CrmContact $c, array $over = []): CrmProposal
    {
        return CrmProposal::create(array_merge([
            'company_id' => $this->company->id,
            'contact_id' => $c->id,
            'subject' => 'Q1 supply offer',
            'body' => 'We can supply your full list at the agreed rates.',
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
        $proposalManager = $this->scopedUser(['crm.proposals.manage']);
        $viewer = $this->scopedUser(['crm.view']);

        $adminNames = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (self::WRITE_TOOLS as $tool) {
            $this->assertContains($tool, $adminNames, "{$tool} missing for admin");
        }
        $this->assertContains('crm_proposal_templates', $adminNames);

        $pmNames = collect(ToolCatalog::forUser($proposalManager))->pluck('name');
        foreach (self::WRITE_TOOLS as $tool) {
            $this->assertContains($tool, $pmNames, "{$tool} missing for crm.proposals.manage");
        }

        $viewNames = collect(ToolCatalog::forUser($viewer))->pluck('name');
        $this->assertContains('crm_proposal_templates', $viewNames, 'template list is a read');
        foreach (self::WRITE_TOOLS as $tool) {
            $this->assertNotContains($tool, $viewNames, "{$tool} leaked to read-only tier");
        }
        $res = $this->execAs('create_crm_proposal', ['contact' => 'X', 'subject' => 'Y', 'body' => 'Z'], $viewer);
        $this->assertStringContainsStringIgnoringCase('permission', $res['summary'] ?? json_encode($res));
    }

    public function test_template_list_read(): void
    {
        [$actor] = $this->context();
        CrmProposalTemplate::create([
            'company_id' => $this->company->id,
            'subject' => 'Standard supply offer',
            'body' => 'Dear client, …',
            'created_by' => $actor->id,
        ]);
        $res = $this->execAs('crm_proposal_templates', [], $actor);
        $this->assertStringContainsString('Standard supply offer', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_create_proposal_preview_then_confirm(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();
        Queue::fake();

        $preview = $this->execAs('create_crm_proposal', [
            'contact' => 'Amina', 'subject' => 'Q1 supply offer',
            'body' => 'We can supply your full list.',
        ], $actor);
        $this->assertSame(0, CrmProposal::count(), 'preview must not write');
        $this->assertStringContainsString('stays a draft, nothing is emailed', $preview['summary']);
        $this->assertEnglish($preview);

        $res = $this->execAs('create_crm_proposal', [
            'contact' => 'Amina', 'subject' => 'Q1 supply offer',
            'body' => 'We can supply your full list.',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame(1, CrmProposal::count());
        $p = CrmProposal::first();
        $this->assertSame('draft', $p->status);
        $this->assertSame('Q1 supply offer', $p->subject);
        $this->assertSame($contact->id, $p->contact_id);
        Queue::assertNothingPushed();
        $this->assertStringContainsString('draft', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_create_from_template_and_validation(): void
    {
        [$actor] = $this->context();
        $this->contact();
        $tpl = CrmProposalTemplate::create([
            'company_id' => $this->company->id,
            'subject' => 'Standard supply offer',
            'body' => 'Dear client, …',
            'created_by' => $actor->id,
        ]);

        $res = $this->confirmed('create_crm_proposal', [
            'contact' => 'Amina', 'subject' => 'Tailored offer',
            'body' => 'Per our call.', 'template' => 'Standard supply',
        ], $actor);
        $this->assertSame($tpl->id, CrmProposal::first()->template_id);
        $this->assertEnglish($res);

        // Validation stays in English.
        $res = $this->execAs('create_crm_proposal', ['contact' => 'Amina', 'body' => 'x'], $actor);
        $this->assertStringContainsString('needs a subject', $res['summary']);
        $res = $this->execAs('create_crm_proposal', ['contact' => 'Nobody', 'subject' => 'x', 'body' => 'y'], $actor);
        $this->assertStringContainsString('No contact matching', $res['summary']);
        $res = $this->execAs('create_crm_proposal', ['contact' => 'Amina', 'subject' => 'x', 'body' => 'y', 'template' => 'Narnia'], $actor);
        $this->assertStringContainsString('No proposal template matching', $res['summary']);
        $this->assertSame(1, CrmProposal::count());
    }

    public function test_update_and_status_lifecycle(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();
        $p = $this->proposal($contact);

        // Update preview shows the diff; confirm applies.
        $preview = $this->execAs('update_crm_proposal', [
            'proposal' => 'supply offer', 'subject' => 'Q1 revised offer',
        ], $actor);
        $this->assertStringContainsString('subject → Q1 revised offer', $preview['summary']);
        $res = $this->execAs('update_crm_proposal', [
            'proposal' => 'supply offer', 'subject' => 'Q1 revised offer',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame('Q1 revised offer', $p->fresh()->subject);
        $this->assertEnglish($res);

        // Mark sent — records only, no email.
        Queue::fake();
        $res = $this->confirmed('update_crm_proposal_status', ['proposal' => 'revised offer', 'status' => 'sent'], $actor);
        $this->assertSame('sent', $p->fresh()->status);
        $this->assertStringContainsString('no email was sent', $res['summary']);
        Queue::assertNothingPushed();

        // Sent proposals can't be edited — refused upfront.
        $res = $this->execAs('update_crm_proposal', ['proposal' => 'revised offer', 'subject' => 'X'], $actor);
        $this->assertStringContainsString('only drafts and revised proposals can be edited', $res['summary']);

        // Client answers → accepted.
        $res = $this->confirmed('update_crm_proposal_status', ['proposal' => 'revised offer', 'status' => 'accepted'], $actor);
        $this->assertSame('accepted', $p->fresh()->status);
    }

    public function test_send_dispatches_real_email_bluntly(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();
        $p = $this->proposal($contact);
        Queue::fake();

        // Preview states the recipient bluntly.
        $preview = $this->execAs('send_crm_proposal', ['proposal' => 'supply offer'], $actor);
        $this->assertStringContainsString('email proposal', $preview['summary']);
        $this->assertStringContainsString('amina@example.com', $preview['summary']);
        $this->assertStringContainsString('real message leaves this system', $preview['summary']);
        $this->assertEnglish($preview);
        Queue::assertNothingPushed();
        $this->assertSame('draft', $p->fresh()->status, 'preview must not flip status');

        // Confirm → the real job is queued, status flips, activity logged.
        $res = $this->execAs('send_crm_proposal', [
            'proposal' => 'supply offer', 'confirm_token' => $preview['confirm_token'],
        ], $actor);
        Queue::assertPushed(SendProposalEmail::class, fn ($job) => true);
        $this->assertSame('sent', $p->fresh()->status);
        $this->assertNotNull($p->fresh()->sent_at);
        $this->assertStringContainsString('queued for delivery to amina@example.com', $res['summary']);
        $this->assertEnglish($res);

        // The page's own side-effect: a completed "Proposal sent" activity.
        $this->assertTrue(CrmFollowup::where('title', 'Proposal sent')->exists());
    }

    public function test_send_recipient_override_warns_bluntly(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();
        $this->proposal($contact);
        Queue::fake();

        $preview = $this->execAs('send_crm_proposal', [
            'proposal' => 'supply offer', 'recipient' => 'buyer@othercorp.com',
        ], $actor);
        $this->assertStringContainsString('buyer@othercorp.com', $preview['summary']);
        $this->assertStringContainsString('differs from the contact', $preview['summary']);
        $this->assertStringContainsString('amina@example.com', $preview['summary']);

        $res = $this->execAs('send_crm_proposal', [
            'proposal' => 'supply offer', 'recipient' => 'buyer@othercorp.com',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('queued for delivery to buyer@othercorp.com', $res['summary']);
        Queue::assertPushed(SendProposalEmail::class);
    }

    public function test_send_requires_recipient_and_advance_stage(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact(['email' => null]);
        $this->proposal($contact);
        Queue::fake();

        $res = $this->execAs('send_crm_proposal', ['proposal' => 'supply offer'], $actor);
        $this->assertStringContainsString('No recipient', $res['summary']);

        // With a recipient + stage advance.
        $res = $this->confirmed('send_crm_proposal', [
            'proposal' => 'supply offer', 'recipient' => 'direct@example.com',
            'advance stage' => 'Negotiation',
        ], $actor);
        $this->assertStringContainsString('moved to Negotiation', $res['summary']);
        $this->assertSame('Negotiation', $contact->fresh()->lifeStage->name);
        Queue::assertPushed(SendProposalEmail::class);
    }

    public function test_delete_proposal(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();
        $p = $this->proposal($contact);
        $sent = $this->proposal($contact, ['subject' => 'Sent offer', 'status' => 'sent', 'sent_at' => now()]);

        // Sent refused upfront — no token issued.
        $res = $this->execAs('delete_crm_proposal', ['proposal' => 'Sent offer'], $actor);
        $this->assertStringContainsString('will not delete', $res['summary']);
        $this->assertNotNull($sent->fresh());

        // Draft deletes after confirm.
        $preview = $this->execAs('delete_crm_proposal', ['proposal' => 'supply offer'], $actor);
        $this->assertStringContainsString('permanently', $preview['summary']);
        $res = $this->execAs('delete_crm_proposal', [
            'proposal' => 'supply offer', 'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertNull($p->fresh());
        $this->assertStringContainsString('deleted', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_scoped_visibility_on_writes(): void
    {
        [$actor] = $this->context();
        $restricted = $this->scopedUser(['crm.proposals.manage', 'crm.view']);
        $contact = $this->contact();
        $p = $this->proposal($contact); // created by actor, contact assigned to actor

        $res = $this->execAs('update_crm_proposal_status', ['proposal' => 'supply offer', 'status' => 'accepted'], $restricted);
        $this->assertStringContainsString('No proposal matching', $res['summary']);
        $this->assertSame('draft', $p->fresh()->status);
    }
}
