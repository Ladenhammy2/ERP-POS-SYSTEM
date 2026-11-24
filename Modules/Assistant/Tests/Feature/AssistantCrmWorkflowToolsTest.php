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
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmFollowup;
use Tests\TestCase;

/**
 * CRM writes — the contact & follow-up workflow: create/update/assign
 * contacts, schedule/edit/complete/cancel/delete follow-ups. Every
 * mutation previews first and needs a one-time confirm_token; the
 * preview records nothing. Responses stay plain English — no raw
 * codes, column names or table names.
 */
class AssistantCrmWorkflowToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Company $company;

    private const WRITE_TOOLS = [
        'create_crm_contact', 'update_crm_contact', 'assign_crm_contact',
        'convert_crm_contact', 'delete_crm_contact',
        'create_crm_followup', 'update_crm_followup', 'update_crm_followup_status',
        'delete_crm_followup',
    ];

    private const BANNED = [
        'contact_id', 'source_id', 'life_stage_id', 'assigned_to', 'company_id',
        'branch_id', 'sale_id', 'category_id', 'contact_status', 'start_datetime',
        'end_datetime', 'lead_followup', 'customer_followup', 'invoice_followup',
        'is_recurring', 'recurrence_interval', 'recurrence_type',
        'marketing_opt_in', 'unsubscribe_token', 'unsubscribed_at', 'pii_hash',
        'anonymized_at', 'crm_leads_and_customers', 'crm_followups',
        'crm_sources', 'crm_life_stages', 'created_by', 'alternate_number',
        'address_line_1', 'zip_code', 'customer_id', 'converted_at',
        'supplier_id',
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
            'mobile' => '+255700000001',
            'assigned_to' => $this->actor->id,
            'created_by' => $this->actor->id,
        ], $over));
    }

    private function followup(CrmContact $c, array $over = []): CrmFollowup
    {
        return CrmFollowup::create(array_merge([
            'company_id' => $this->company->id,
            'contact_id' => $c->id,
            'title' => 'Call about pricing',
            'start_datetime' => now()->addHour(),
            'status' => 'scheduled',
            'type' => 'lead_followup',
            'assigned_to' => $this->actor->id,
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
        $leadManager = $this->scopedUser(['crm.leads.manage']);
        $followupManager = $this->scopedUser(['crm.followups.manage']);
        $viewer = $this->scopedUser(['crm.view']);

        $adminNames = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (self::WRITE_TOOLS as $tool) {
            $this->assertContains($tool, $adminNames, "{$tool} missing for admin");
        }

        $leadNames = collect(ToolCatalog::forUser($leadManager))->pluck('name');
        $this->assertContains('create_crm_contact', $leadNames);
        $this->assertContains('update_crm_contact', $leadNames);
        $this->assertContains('assign_crm_contact', $leadNames);
        $this->assertContains('convert_crm_contact', $leadNames);
        $this->assertNotContains('delete_crm_contact', $leadNames, 'deletion needs the dedicated grant');
        $this->assertNotContains('create_crm_followup', $leadNames, 'follow-ups need their own grant');

        $deleter = $this->scopedUser(['crm.contacts.delete']);
        $this->assertContains('delete_crm_contact', collect(ToolCatalog::forUser($deleter))->pluck('name'));

        $fupNames = collect(ToolCatalog::forUser($followupManager))->pluck('name');
        foreach (['create_crm_followup', 'update_crm_followup', 'update_crm_followup_status', 'delete_crm_followup'] as $tool) {
            $this->assertContains($tool, $fupNames, "{$tool} missing for crm.followups.manage");
        }
        $this->assertNotContains('create_crm_contact', $fupNames);

        $viewNames = collect(ToolCatalog::forUser($viewer))->pluck('name');
        foreach (self::WRITE_TOOLS as $tool) {
            $this->assertNotContains($tool, $viewNames, "{$tool} leaked to read-only tier");
        }
        $res = $this->execAs('create_crm_contact', ['type' => 'lead', 'first name' => 'X'], $viewer);
        $this->assertStringContainsStringIgnoringCase('permission', $res['summary'] ?? json_encode($res));
    }

    public function test_create_contact_preview_then_confirm(): void
    {
        [$actor] = $this->context();
        $this->assertSame(0, CrmContact::count());

        // Preview records nothing.
        $preview = $this->execAs('create_crm_contact', [
            'type' => 'lead', 'first name' => 'Neema', 'last name' => 'Komba',
            'email' => 'neema@example.com', 'phone' => '+255711222333',
            'source' => 'Referral', 'stage' => 'Qualified',
        ], $actor);
        $this->assertSame(0, CrmContact::count(), 'preview must not write');
        $this->assertStringContainsString('Neema Komba', $preview['summary']);
        $this->assertStringContainsString('auto-assigned', $preview['summary']);
        $this->assertEnglish($preview);

        // Confirm creates through the real controller.
        $res = $this->execAs('create_crm_contact', [
            'type' => 'lead', 'first name' => 'Neema', 'last name' => 'Komba',
            'email' => 'neema@example.com', 'phone' => '+255711222333',
            'source' => 'Referral', 'stage' => 'Qualified',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame(1, CrmContact::count());
        $c = CrmContact::first();
        $this->assertSame('Neema', $c->first_name);
        $this->assertSame('Qualified', $c->lifeStage->name);
        $this->assertStringContainsString('Created', $res['summary']);
        $this->assertStringContainsString('Neema', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_create_contact_surfaces_duplicate_warning(): void
    {
        [$actor] = $this->context();
        $this->contact(); // amina@example.com / +255700000001

        // The preview warns BEFORE anything is written.
        $preview = $this->execAs('create_crm_contact', [
            'type' => 'customer', 'first name' => 'Amina', 'last name' => 'Copy',
            'email' => 'amina@example.com',
        ], $actor);
        $this->assertStringContainsString('DUPLICATE WARNING', $preview['summary']);
        $this->assertStringContainsString('Amina Yusuf', $preview['summary']);
        $this->assertSame(1, CrmContact::count());
        $this->assertEnglish($preview);

        // Confirming still creates — the warning is not a block — and the
        // controller's own duplicate list comes back named.
        $res = $this->execAs('create_crm_contact', [
            'type' => 'customer', 'first name' => 'Amina', 'last name' => 'Copy',
            'email' => 'amina@example.com', 'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame(2, CrmContact::count());
        $this->assertStringContainsString('Possible duplicates', $res['summary']);
        $this->assertStringContainsString('Amina Yusuf', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_create_contact_validation_in_english(): void
    {
        [$actor] = $this->context();
        $res = $this->execAs('create_crm_contact', ['type' => 'lead'], $actor);
        $this->assertStringContainsString('first name or a company', $res['summary']);
        $res = $this->execAs('create_crm_contact', ['type' => 'bogus', 'company' => 'Acme'], $actor);
        $this->assertStringContainsStringIgnoringCase('unknown contact type', $res['summary']);
        $res = $this->execAs('create_crm_contact', ['type' => 'lead', 'company' => 'Acme', 'stage' => 'Narnia'], $actor);
        $this->assertStringContainsString('No pipeline stage matching', $res['summary']);
        $this->assertSame(0, CrmContact::count());
    }

    public function test_update_and_assign_contact(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();
        $other = $this->scopedUser(['crm.leads.manage']);
        $other->update(['name' => 'Bob Manager']);

        $res = $this->confirmed('update_crm_contact', [
            'contact' => 'Amina', 'stage' => 'Negotiation', 'phone' => '+2557999',
            'unsubscribed' => true,
        ], $actor);
        $this->assertStringContainsString('Updated Amina', $res['summary']);
        $fresh = $contact->fresh();
        $this->assertSame('Negotiation', $fresh->lifeStage->name);
        $this->assertSame('+2557999', $fresh->mobile);
        $this->assertNotNull($fresh->unsubscribed_at);
        $this->assertFalse((bool) $fresh->marketing_opt_in);
        $this->assertEnglish($res);

        // Preview shows the diff in English.
        $preview = $this->execAs('update_crm_contact', ['contact' => 'Amina', 'city' => 'Arusha'], $actor);
        $this->assertStringContainsString('city → Arusha', $preview['summary']);

        // A scoped user cannot reach the contact (not theirs) — before it
        // is assigned to them.
        $res = $this->execAs('update_crm_contact', ['contact' => 'Amina', 'city' => 'Mwanza'], $other);
        $this->assertStringContainsString('No contact matching', $res['summary']);
        $this->assertNull($contact->fresh()->city, 'foreign writes must not persist');

        // Assign.
        $preview = $this->execAs('assign_crm_contact', ['contact' => 'Amina', 'assignee' => 'Bob'], $actor);
        $this->assertStringContainsString('Bob Manager', $preview['summary']);
        $res = $this->execAs('assign_crm_contact', [
            'contact' => 'Amina', 'assignee' => 'Bob',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame($other->id, $contact->fresh()->assigned_to);
        $this->assertStringContainsString('to Bob Manager', $res['summary']);
        $this->assertEnglish($res);

        // After the assignment the contact IS in their slice — the preview
        // resolves it (nothing written until they confirm).
        $preview = $this->execAs('update_crm_contact', ['contact' => 'Amina', 'city' => 'Mwanza'], $other);
        $this->assertStringContainsString('city → Mwanza', $preview['summary']);
        $this->assertNull($contact->fresh()->city, 'previews must not persist');
    }

    public function test_create_followup_preview_then_confirm(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();

        $preview = $this->execAs('create_crm_followup', [
            'contact' => 'Amina', 'title' => 'Demo call', 'type' => 'lead',
            'starts' => now()->addDay()->format('Y-m-d H:i'), 'category' => 'Phone Call',
        ], $actor);
        $this->assertSame(0, CrmFollowup::count(), 'preview must not write');
        $this->assertStringContainsString('Demo call', $preview['summary']);
        $this->assertStringContainsString('lead follow-up', $preview['summary']);
        $this->assertEnglish($preview);

        $res = $this->execAs('create_crm_followup', [
            'contact' => 'Amina', 'title' => 'Demo call', 'type' => 'lead',
            'starts' => now()->addDay()->format('Y-m-d H:i'), 'category' => 'Phone Call',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame(1, CrmFollowup::count());
        $f = CrmFollowup::first();
        $this->assertSame('Demo call', $f->title);
        $this->assertSame('lead_followup', $f->type);
        $this->assertSame('scheduled', $f->status);
        $this->assertEnglish($res);
    }

    public function test_recurring_followup_materializes_occurrences(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();

        $preview = $this->execAs('create_crm_followup', [
            'contact' => 'Amina', 'title' => 'Weekly check-in', 'type' => 'customer',
            'starts' => now()->addDay()->format('Y-m-d H:i'),
            'recurring' => true, 'every' => 1, 'unit' => 'weeks',
        ], $actor);
        $this->assertStringContainsString('recurring every 1 weeks', $preview['summary']);

        $res = $this->execAs('create_crm_followup', [
            'contact' => 'Amina', 'title' => 'Weekly check-in', 'type' => 'customer',
            'starts' => now()->addDay()->format('Y-m-d H:i'),
            'recurring' => true, 'every' => 1, 'unit' => 'weeks',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertGreaterThan(1, CrmFollowup::count(), 'recurrence should materialize occurrences');
        $this->assertStringContainsString('occurrences', $res['summary']);
    }

    public function test_update_complete_cancel_delete_followup(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();
        $f = $this->followup($contact);

        // Update — reschedule + retitle.
        $res = $this->confirmed('update_crm_followup', [
            'followup' => 'pricing', 'title' => 'Pricing call v2',
            'starts' => now()->addDays(2)->format('Y-m-d H:i'),
        ], $actor);
        $this->assertSame('Pricing call v2', $f->fresh()->title);
        $this->assertStringContainsString('Pricing call v2', $res['summary']);
        $this->assertEnglish($res);

        // Complete.
        $res = $this->confirmed('update_crm_followup_status', [
            'followup' => 'Pricing call v2', 'status' => 'completed',
        ], $actor);
        $this->assertSame('completed', $f->fresh()->status);
        $this->assertStringContainsString('marked completed', $res['summary']);

        // Cancel another one.
        $f2 = $this->followup($contact, ['title' => 'Site visit']);
        $res = $this->confirmed('update_crm_followup_status', [
            'followup' => 'Site visit', 'status' => 'cancelled',
        ], $actor);
        $this->assertSame('cancelled', $f2->fresh()->status);

        // Delete — preview offers the softer alternative.
        $preview = $this->execAs('delete_crm_followup', ['followup' => 'Site visit'], $actor);
        $this->assertStringContainsString('permanently', $preview['summary']);
        $res = $this->execAs('delete_crm_followup', [
            'followup' => 'Site visit', 'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertNull($f2->fresh());
        $this->assertStringContainsString('deleted', $res['summary']);

        // Validation stays in English.
        $res = $this->execAs('update_crm_followup_status', ['followup' => 'Pricing', 'status' => 'bogus'], $actor);
        $this->assertStringContainsStringIgnoringCase('unknown status', $res['summary']);
        $res = $this->execAs('delete_crm_followup', ['followup' => 'nonexistent task'], $actor);
        $this->assertStringContainsString('No follow-up matching', $res['summary']);
    }

    public function test_followup_visibility_tier_on_writes(): void
    {
        [$actor] = $this->context();
        $restricted = $this->scopedUser(['crm.followups.manage', 'crm.view']);
        $contact = $this->contact(); // assigned to actor, not restricted
        $f = $this->followup($contact); // assigned/created by actor

        // The restricted user cannot find the follow-up at all.
        $res = $this->execAs('update_crm_followup_status', ['followup' => 'pricing', 'status' => 'completed'], $restricted);
        $this->assertStringContainsString('No follow-up matching', $res['summary']);
        $this->assertSame('scheduled', $f->fresh()->status);

        // Their own follow-up resolves and completes.
        $own = $this->followup($contact, ['title' => 'My call', 'assigned_to' => $restricted->id, 'created_by' => $restricted->id]);
        $res = $this->confirmed('update_crm_followup_status', ['followup' => 'My call', 'status' => 'completed'], $restricted);
        $this->assertSame('completed', $own->fresh()->status);
    }

    public function test_confirm_token_is_one_time_and_target_bound(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();
        $f = $this->followup($contact);

        $preview = $this->execAs('update_crm_followup_status', ['followup' => 'pricing', 'status' => 'completed'], $actor);
        $token = $preview['confirm_token'];

        // Once consumed, the same token cannot be replayed.
        $this->execAs('update_crm_followup_status', ['followup' => 'pricing', 'status' => 'completed', 'confirm_token' => $token], $actor);
        $this->assertSame('completed', $f->fresh()->status);

        $f->refresh()->update(['status' => 'scheduled']);
        $res = $this->execAs('update_crm_followup_status', ['followup' => 'pricing', 'status' => 'completed', 'confirm_token' => $token], $actor);
        $this->assertArrayNotHasKey('data', $res); // re-previewed, not executed
        $this->assertStringContainsString('About to mark', $res['summary']);
        $this->assertSame('scheduled', $f->fresh()->status, 'consumed token must not execute twice');

        // A token for a different action does not cross-apply.
        $other = $this->execAs('delete_crm_followup', ['followup' => 'pricing'], $actor);
        $res = $this->execAs('update_crm_followup_status', ['followup' => 'pricing', 'status' => 'cancelled', 'confirm_token' => $other['confirm_token']], $actor);
        $this->assertStringContainsString('About to mark', $res['summary']); // fresh preview
        $this->assertSame('scheduled', $f->fresh()->status);
    }

    public function test_convert_lead_creates_real_customer(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();
        $this->assertSame(0, \App\Models\POSbot\Customer::count());

        $preview = $this->execAs('convert_crm_contact', ['contact' => 'Amina'], $actor);
        $this->assertStringContainsString('REAL customer record', $preview['summary']);
        $this->assertStringContainsString('Amina Yusuf', $preview['summary']);
        $this->assertSame(0, \App\Models\POSbot\Customer::count(), 'preview must not create');
        $this->assertEnglish($preview);

        $res = $this->execAs('convert_crm_contact', [
            'contact' => 'Amina', 'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $fresh = $contact->fresh();
        $this->assertSame('customer', $fresh->type);
        $this->assertSame('converted', $fresh->contact_status);
        $this->assertNotNull($fresh->customer_id);

        $customer = \App\Models\POSbot\Customer::first();
        $this->assertSame('Amina Yusuf', $customer->name);
        $this->assertSame('amina@example.com', $customer->email);
        $this->assertSame('+255700000001', $customer->phone);
        $this->assertSame($customer->id, $fresh->customer_id);
        $this->assertStringContainsString('now exists in the customer list', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_convert_links_existing_customer(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();
        $cust = \App\Models\POSbot\Customer::create([
            'company_id' => $this->company->id, 'name' => 'Yusuf Trading',
            'code' => 'CUST-900', 'is_active' => true,
        ]);

        $preview = $this->execAs('convert_crm_contact', ['contact' => 'Amina', 'customer' => 'Yusuf Trading'], $actor);
        $this->assertStringContainsString('linking the existing customer', $preview['summary']);
        $this->assertStringContainsString('CUST-900', $preview['summary']);

        $res = $this->execAs('convert_crm_contact', [
            'contact' => 'Amina', 'customer' => 'Yusuf Trading',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame($cust->id, $contact->fresh()->customer_id);
        $this->assertSame(1, \App\Models\POSbot\Customer::count(), 'linking must not create a record');
        $this->assertEnglish($res);
    }

    public function test_convert_refuses_non_lead_and_validates(): void
    {
        [$actor] = $this->context();
        $this->contact();
        $this->contact(['type' => 'customer', 'first_name' => 'Baraka', 'email' => 'b@x.com', 'mobile' => '+255700000002']);

        $res = $this->execAs('convert_crm_contact', ['contact' => 'Baraka'], $actor);
        $this->assertStringContainsString('only leads can be converted', $res['summary']);
        $this->assertSame(0, \App\Models\POSbot\Customer::count(), 'refusal must not create a record');
        $this->assertEnglish($res);
    }

    public function test_delete_contact_reason_bound(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();

        $preview = $this->execAs('delete_crm_contact', [
            'contact' => 'Amina', 'reason' => 'duplicate entry',
        ], $actor);
        $this->assertStringContainsString('permanently', $preview['summary']);
        $this->assertStringContainsString('duplicate entry', $preview['summary']);
        $this->assertNotNull($contact->fresh(), 'preview must not delete');
        $this->assertEnglish($preview);

        $res = $this->execAs('delete_crm_contact', [
            'contact' => 'Amina', 'reason' => 'duplicate entry',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertNull($contact->fresh());
        $this->assertStringContainsString('audit trail', $res['summary']);

        $audit = \App\Models\HRMbot\AuditLog::where('action', 'deleted')->latest()->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('duplicate entry', $audit->description);
    }

    public function test_delete_contact_with_history_refuses_upfront(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();
        $this->followup($contact);

        $res = $this->execAs('delete_crm_contact', [
            'contact' => 'Amina', 'reason' => 'duplicate entry',
        ], $actor);
        $this->assertArrayNotHasKey('confirm_token', $res, 'history-blocked delete must not mint a token');
        $this->assertStringContainsString('cannot be deleted', $res['summary']);
        $this->assertStringContainsString('follow-ups', $res['summary']);
        $this->assertStringContainsString('inactive', $res['summary']);
        $this->assertNotNull($contact->fresh());
        $this->assertEnglish($res);
    }

    public function test_delete_needs_reason_and_both_grants(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact();

        $res = $this->execAs('delete_crm_contact', ['contact' => 'Amina', 'reason' => 'dup'], $actor);
        $this->assertStringContainsString('at least 5 characters', $res['summary']);

        // The delete grant alone is not enough — the route also gates on
        // leads.manage, and the replay mirrors it.
        $deleterOnly = $this->scopedUser(['crm.contacts.delete']);
        $res = $this->execAs('delete_crm_contact', ['contact' => 'Amina', 'reason' => 'duplicate entry'], $deleterOnly);
        $this->assertStringContainsStringIgnoringCase('not permitted', $res['summary']);
        $this->assertNotNull($contact->fresh());
    }
}
