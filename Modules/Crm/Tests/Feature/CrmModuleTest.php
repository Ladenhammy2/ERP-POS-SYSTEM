<?php

namespace Modules\Crm\Tests\Feature;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use Modules\Crm\Database\Seeders\CrmSeeder;
use Modules\Crm\Models\CrmCampaign;
use Modules\Crm\Models\CrmCampaignLog;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmContactLogin;
use Modules\Crm\Models\CrmFollowup;
use Modules\Crm\Models\CrmLifeStage;
use Modules\Crm\Models\CrmProposal;
use Modules\Crm\Models\CrmSource;
use Modules\Crm\Services\CampaignDispatchService;
use Modules\Crm\Services\LeadConversionService;
use Modules\Crm\Services\OverdueInvoiceFollowupService;
use Tests\TestCase;

class CrmModuleTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompanyScope(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);

        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

    private function makeContact(Company $company, array $attrs = []): CrmContact
    {
        // marketing_opt_in defaults to true here so fixtures behave like
        // the grandfathered pre-migration base (opted-in existing contacts).
        return CrmContact::create(array_merge([
            'company_id' => $company->id,
            'type' => 'lead',
            'contact_status' => 'active',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane@example.com',
            'mobile' => '0712000000',
            'marketing_opt_in' => true,
        ], $attrs));
    }

    private function makeStaff(Company $company, array $codes): User
    {
        // role code is looked up from users.role — unique per fixture.
        $code = 'crm_'.substr(uniqid(), -6);
        $role = \App\Models\Role::create(['name' => 'CRM '.$code, 'code' => $code, 'status' => 'active']);
        foreach ($codes as $perm) {
            $role->permissions()->attach(
                \App\Models\Permission::firstOrCreate(['code' => $perm], ['name' => $perm, 'status' => 'active'])
            );
        }
        $user = User::factory()->create(['role' => $code]);
        $user->companies()->attach($company);

        return $user;
    }

    private function makeSale(Company $company, array $attrs = []): Sale
    {
        return Sale::create(array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'invoice_no' => 'INV-'.uniqid(),
            'sale_date' => now()->subDays(10)->toDateString(),
            'due_date' => now()->subDay()->toDateString(),
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 500,
            'amount_paid' => 0,
            'balance_due' => 500,
        ], $attrs));
    }

    // ---------- Seeder ----------

    public function test_seeder_creates_metadata_and_permissions_idempotently(): void
    {
        [, $company] = $this->setupCompanyScope();

        CrmSeeder::seedPermissions();
        CrmSeeder::seedForCompany($company->id);
        CrmSeeder::seedForCompany($company->id); // second run must not duplicate

        $this->assertEquals(7, CrmSource::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertEquals(6, CrmLifeStage::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertDatabaseHas('crm_settings', ['company_id' => $company->id]);
        $this->assertDatabaseHas('permissions', ['code' => 'crm.view']);

        $settings = \Modules\Crm\Models\CrmSetting::withoutGlobalScopes()->where('company_id', $company->id)->first();
        $this->assertNotNull($settings->default_life_stage_id);
        $this->assertNotNull($settings->default_lead_source_id);
    }

    // ---------- Contacts ----------

    public function test_contact_crud(): void
    {
        [$user] = $this->setupCompanyScope();

        $res = $this->actingAs($user)->postJson('crm/api/contacts', [
            'type' => 'lead',
            'first_name' => 'John',
            'last_name' => 'Lead',
            'email' => 'john@lead.test',
        ]);
        $res->assertCreated();
        $id = $res->json('data.id');

        $this->actingAs($user)->getJson('crm/api/contacts')->assertOk()
            ->assertJsonFragment(['email' => 'john@lead.test']);

        $this->actingAs($user)->putJson("crm/api/contacts/{$id}", ['company_name' => 'Acme Inc'])
            ->assertOk()->assertJsonPath('data.company_name', 'Acme Inc');

        $this->actingAs($user)->deleteJson("crm/api/contacts/{$id}", ['reason' => 'test cleanup'])
            ->assertOk();
        $this->assertDatabaseMissing('crm_leads_and_customers', ['id' => $id]);
    }

    public function test_contacts_are_company_scoped(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $other = Company::create(['name' => 'Other', 'is_active' => true]);

        CrmContact::withoutGlobalScopes()->create([
            'company_id' => $other->id,
            'type' => 'lead',
            'first_name' => 'Hidden',
            'email' => 'hidden@other.test',
        ]);

        $res = $this->actingAs($user)->getJson('crm/api/contacts');
        $res->assertOk();
        $this->assertEmpty(collect($res->json('data'))->where('email', 'hidden@other.test'));
    }

    public function test_contacts_require_permission(): void
    {
        [, $company] = $this->setupCompanyScope();
        $limited = User::factory()->create(['role' => 'user']);
        $limited->companies()->attach($company);

        $this->actingAs($limited)->getJson('crm/api/contacts')->assertForbidden();
        $this->actingAs($limited)->postJson('crm/api/contacts', ['type' => 'lead', 'first_name' => 'X'])->assertForbidden();
    }

    public function test_contact_requires_name_or_company(): void
    {
        [$user] = $this->setupCompanyScope();

        $this->actingAs($user)->postJson('crm/api/contacts', ['type' => 'lead'])
            ->assertUnprocessable();
    }

    // ---------- Conversion ----------

    public function test_lead_conversion_creates_customer_and_links(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);

        $res = $this->actingAs($user)->postJson("crm/api/contacts/{$contact->id}/convert");
        $res->assertOk();

        $contact->refresh();
        $this->assertEquals('customer', $contact->type);
        $this->assertEquals('converted', $contact->contact_status);
        $this->assertNotNull($contact->converted_at);
        $this->assertNotNull($contact->customer_id);
        $this->assertDatabaseHas('customers', [
            'id' => $contact->customer_id,
            'company_id' => $company->id,
            'name' => 'Jane Doe',
        ]);
    }

    public function test_conversion_rejects_non_lead(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company, ['type' => 'customer']);

        $this->actingAs($user)->postJson("crm/api/contacts/{$contact->id}/convert")
            ->assertUnprocessable();
    }

    // ---------- Follow-ups ----------

    public function test_followup_crud_and_status(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);

        $res = $this->actingAs($user)->postJson('crm/api/followups', [
            'contact_id' => $contact->id,
            'title' => 'Call to qualify',
            'start_datetime' => now()->addDay()->toDateTimeString(),
            'type' => 'lead_followup',
        ]);
        $res->assertCreated();
        $id = $res->json('data.id');

        $this->actingAs($user)->putJson("crm/api/followups/{$id}/status", ['status' => 'completed'])
            ->assertOk();
        $this->assertDatabaseHas('crm_followups', ['id' => $id, 'status' => 'completed']);
    }

    public function test_recurring_followup_creates_occurrences(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);

        $res = $this->actingAs($user)->postJson('crm/api/followups', [
            'contact_id' => $contact->id,
            'title' => 'Weekly check-in',
            'start_datetime' => now()->addDay()->toDateTimeString(),
            'type' => 'lead_followup',
            'is_recurring' => true,
            'recurrence_interval' => 1,
            'recurrence_type' => 'weeks',
        ]);
        $res->assertCreated();
        $this->assertGreaterThan(1, $res->json('occurrences'));
        $this->assertEquals(
            $res->json('occurrences'),
            CrmFollowup::where('contact_id', $contact->id)->count()
        );
    }

    public function test_overdue_invoice_followup_generation(): void
    {
        [, $company] = $this->setupCompanyScope();
        $customer = Customer::create([
            'company_id' => $company->id, 'branch_id' => null,
            'name' => 'Overdue Cust', 'code' => 'OC-'.uniqid(),
        ]);
        $contact = $this->makeContact($company, ['type' => 'customer', 'customer_id' => $customer->id]);
        $sale = $this->makeSale($company, ['customer_id' => $customer->id]);

        $service = new OverdueInvoiceFollowupService;
        $created = $service->generate($company->id);
        $this->assertEquals(1, $created);

        // Idempotent — second run creates nothing while a follow-up is open.
        $this->assertEquals(0, $service->generate($company->id));

        $followup = CrmFollowup::withoutGlobalScopes()->where('sale_id', $sale->id)->first();
        $this->assertEquals('overdue', $followup->status);
        $this->assertEquals('invoice_followup', $followup->type);
        $this->assertEquals($contact->id, $followup->contact_id);
    }

    // ---------- Proposals ----------

    public function test_proposal_merge_and_lifecycle(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        CrmSeeder::seedForCompany($company->id);
        $contact = $this->makeContact($company, ['company_name' => 'Acme Corp']);

        $tpl = $this->actingAs($user)->postJson('crm/api/proposal-templates', [
            'subject' => 'Standard Offer',
            'body' => '<p>Dear {contact_name}, proposal for {company_name}.</p>',
        ])->assertCreated()->json('data');

        $res = $this->actingAs($user)->postJson('crm/api/proposals', [
            'contact_id' => $contact->id,
            'template_id' => $tpl['id'],
            'subject' => 'Offer for Acme',
            'body' => '<p>Dear {contact_name}, proposal for {company_name}.</p>',
        ]);
        $res->assertCreated();

        $body = $res->json('data.body');
        $this->assertStringContainsString('Jane Doe', $body);
        $this->assertStringContainsString('Acme Corp', $body);
        $this->assertStringNotContainsString('{contact_name}', $body);
    }

    public function test_proposal_pdf_and_status_flow(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);
        $proposal = CrmProposal::create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'subject' => 'Test',
            'body' => '<p>Hello</p>',
            'status' => 'draft',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)->get("crm/api/proposals/{$proposal->id}/pdf")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($user)->putJson("crm/api/proposals/{$proposal->id}/status", ['status' => 'accepted'])
            ->assertOk();
        $this->assertDatabaseHas('crm_proposals', ['id' => $proposal->id, 'status' => 'accepted']);
    }

    public function test_proposal_template_render_endpoint_and_full_shortcodes(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        CrmSeeder::seedForCompany($company->id);
        $contact = $this->makeContact($company, [
            'company_name' => 'Acme Corp',
            'assigned_to' => $user->id,
        ]);

        // Attachments must be real uploads — the path is minted by the
        // upload endpoint under this company's prefix (C4).
        $upload = $this->actingAs($user)->postJson('crm/api/proposal-templates/upload', [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('profile.pdf', 10, 'application/pdf'),
        ])->assertCreated();
        $attachmentPath = $upload->json('path');

        $tpl = $this->actingAs($user)->postJson('crm/api/proposal-templates', [
            'subject' => 'Proposal for {contact_company} from {business_name}',
            'body' => '<p>Dear {contact_name} ({contact_email}, {contact_mobile}), '
                .'from {business_name} to {contact_company}, assigned: {assigned_user}, on {current_date}.</p>',
            'attachments' => [$attachmentPath],
        ])->assertCreated()->json('data');
        $this->assertEquals([$attachmentPath], $tpl['attachments']);

        $res = $this->actingAs($user)->postJson('crm/api/proposal-templates/render', [
            'template_id' => $tpl['id'],
            'contact_id' => $contact->id,
        ])->assertOk();

        $subject = $res->json('data.subject');
        $body = $res->json('data.body');

        $this->assertStringContainsString('Acme Corp', $subject);
        $this->assertStringContainsString('Test Company', $subject);
        $this->assertStringContainsString('Jane Doe', $body);
        $this->assertStringContainsString('jane@example.com', $body);
        $this->assertStringContainsString('0712000000', $body);
        $this->assertStringContainsString($user->name, $body);
        $this->assertStringNotContainsString('{contact_name}', $body);
        $this->assertStringNotContainsString('{business_name}', $body);
        $this->assertStringNotContainsString('{assigned_user}', $body);
        $this->assertStringNotContainsString('{current_date}', $body);

        // Company scoping — other company's ids must be rejected.
        // saveQuietly keeps the row foreign — the tenant-drift normalizer
        // would re-pin a create() to the acting company.
        $other = Company::create(['name' => 'Other Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        $foreign = new CrmContact([
            'company_id' => $other->id,
            'type' => 'lead',
            'contact_status' => 'active',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
        ]);
        $foreign->saveQuietly();
        $this->actingAs($user)->postJson('crm/api/proposal-templates/render', [
            'template_id' => $tpl['id'],
            'contact_id' => $foreign->id,
        ])->assertUnprocessable();
    }

    public function test_proposal_create_and_send_queues_job_and_logs_activity(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        [$user, $company] = $this->setupCompanyScope();
        CrmSeeder::seedForCompany($company->id);
        $contact = $this->makeContact($company);
        $stage = CrmLifeStage::withoutGlobalScopes()->where('company_id', $company->id)->first();

        $extra = $this->actingAs($user)->postJson('crm/api/proposal-templates/upload', [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('extra.pdf', 10, 'application/pdf'),
        ])->assertCreated()->json('path');

        $res = $this->actingAs($user)->postJson('crm/api/proposals/send', [
            'contact_id' => $contact->id,
            'subject' => 'Offer for Acme',
            'body' => '<p>Hello</p>',
            'attachments' => [$extra],
            'update_life_stage' => true,
            'target_life_stage_id' => $stage->id,
        ])->assertCreated();

        $proposalId = $res->json('data.id');
        $this->assertDatabaseHas('crm_proposals', [
            'id' => $proposalId,
            'status' => 'sent',
            'contact_id' => $contact->id,
        ]);
        $this->assertEquals([$extra],
            CrmProposal::withoutGlobalScopes()->find($proposalId)->attachments);
        $this->assertEquals($stage->id, $contact->fresh()->life_stage_id);

        \Illuminate\Support\Facades\Queue::assertPushed(
            \Modules\Crm\Jobs\SendProposalEmail::class,
            fn ($job) => $job->proposalId === $proposalId && $job->recipient === 'jane@example.com'
        );

        // "Proposal sent" activity under the Email category.
        $emailCategory = \Modules\Crm\Models\CrmFollowupCategory::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('name', 'Email')->first();
        $activity = CrmFollowup::withoutGlobalScopes()
            ->where('contact_id', $contact->id)->where('title', 'Proposal sent')->first();
        $this->assertNotNull($activity);
        $this->assertEquals('completed', $activity->status);
        $this->assertEquals('lead_followup', $activity->type);
        $this->assertEquals($emailCategory?->id, $activity->category_id);
    }

    public function test_existing_proposal_send_uses_same_pipeline(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        [$user, $company] = $this->setupCompanyScope();
        CrmSeeder::seedForCompany($company->id);
        $contact = $this->makeContact($company);
        $proposal = CrmProposal::create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'subject' => 'Draft offer',
            'body' => '<p>Hi</p>',
            'status' => 'draft',
            'created_by' => $user->id,
        ]);

        // Recipient differs from the contact's stored email — must be
        // explicitly confirmed.
        $this->actingAs($user)->postJson("crm/api/proposals/{$proposal->id}/send", [
            'email' => 'override@example.com',
        ])->assertUnprocessable()->assertJson(['recipient_override' => true]);

        $this->actingAs($user)->postJson("crm/api/proposals/{$proposal->id}/send", [
            'email' => 'override@example.com',
            'recipient_confirmed' => true,
        ])->assertOk();

        $this->assertDatabaseHas('crm_proposals', ['id' => $proposal->id, 'status' => 'sent']);
        \Illuminate\Support\Facades\Queue::assertPushed(
            \Modules\Crm\Jobs\SendProposalEmail::class,
            fn ($job) => $job->recipient === 'override@example.com'
        );
        $this->assertDatabaseHas('crm_followups', ['contact_id' => $contact->id, 'title' => 'Proposal sent']);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_proposal',
            'action' => 'sent',
        ]);
    }

    // ---------- Campaigns ----------

    public function test_campaign_enqueue_and_dispatch(): void
    {
        Mail::fake();
        [, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);
        $this->makeContact($company, ['email' => null, 'first_name' => 'NoMail']);

        $campaign = CrmCampaign::create([
            'company_id' => $company->id,
            'name' => 'Launch',
            'campaign_type' => 'email',
            'target_type' => 'all_leads',
            'subject' => 'Hi',
            'message_body' => 'Hello there',
            'status' => 'processing',
        ]);

        $service = new CampaignDispatchService;
        $queued = $service->enqueue($campaign);
        $this->assertEquals(1, $queued); // only the contact with an email

        // Enqueue is idempotent — no duplicates on re-run.
        $this->assertEquals(0, $service->enqueue($campaign));

        $attempted = $service->dispatchPending();
        $this->assertEquals(1, $attempted);
        $this->assertDatabaseHas('crm_campaign_logs', [
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'delivery_status' => 'sent',
        ]);
        $this->assertEquals('completed', $campaign->fresh()->status);
    }

    public function test_campaign_launch_endpoint(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $this->makeContact($company);

        $res = $this->actingAs($user)->postJson('crm/api/campaigns', [
            'name' => 'Launch Me',
            'campaign_type' => 'email',
            'target_type' => 'all_leads',
            'subject' => 'S',
            'message_body' => 'M',
            'launch' => true,
        ]);
        $res->assertCreated();
        $this->assertEquals('processing', $res->json('data.status'));
        $this->assertDatabaseCount('crm_campaign_logs', 1);
    }

    // ---------- Portal ----------

    public function test_portal_login_and_scoped_access(): void
    {
        [, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company, ['type' => 'customer']);
        $customer = Customer::create([
            'company_id' => $company->id, 'branch_id' => null,
            'name' => 'Portal Cust', 'code' => 'PC-'.uniqid(),
        ]);
        $contact->update(['customer_id' => $customer->id]);

        CrmContactLogin::create([
            'contact_id' => $contact->id,
            'username' => 'portaluser',
            'password' => Hash::make('S3cr!pw1'),
            'is_active' => true,
        ]);

        // Bad credentials rejected.
        $this->postJson('crm/api/portal/login', ['username' => 'portaluser', 'password' => 'wrong'])
            ->assertUnprocessable();

        // Unauthenticated portal API is closed.
        $this->getJson('crm/api/portal/invoices')->assertUnauthorized();

        $this->postJson('crm/api/portal/login', ['username' => 'portaluser', 'password' => 'S3cr!pw1'])
            ->assertOk();

        $this->getJson('crm/api/portal/me')->assertOk()
            ->assertJsonPath('data.email', 'jane@example.com');

        // Invoice scoped to the contact's customer + company.
        $this->makeSale($company, ['customer_id' => $customer->id]);
        $otherCustomer = Customer::create([
            'company_id' => $company->id, 'branch_id' => null,
            'name' => 'Not Mine', 'code' => 'NM-'.uniqid(),
        ]);
        $this->makeSale($company, ['customer_id' => $otherCustomer->id]);

        $res = $this->getJson('crm/api/portal/invoices');
        $res->assertOk();
        $this->assertCount(1, $res->json('data'));
    }

    /** Conversion must refuse a customer_id belonging to another tenant. */
    public function test_convert_rejects_foreign_company_customer(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company, ['type' => 'lead']);

        $otherCompany = Company::create([
            'name' => 'Victim Co', 'is_active' => true, 'default_currency_code' => 'USD',
        ]);
        $foreignCustomer = Customer::create([
            'company_id' => $otherCompany->id, 'branch_id' => null,
            'name' => 'Foreign Cust', 'code' => 'FC-'.uniqid(),
        ]);

        $this->actingAs($user)->postJson("crm/api/contacts/{$contact->id}/convert", [
            'customer_id' => $foreignCustomer->id,
        ])->assertUnprocessable();

        $this->assertNull($contact->fresh()->customer_id);
    }

    /** A contact linked to a foreign customer must not see that tenant's ledger. */
    public function test_portal_ledger_rejects_foreign_company_customer(): void
    {
        [, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company, ['type' => 'customer']);

        // Simulates a legacy/corrupt link to another tenant's customer.
        $otherCompany = Company::create([
            'name' => 'Victim Co', 'is_active' => true, 'default_currency_code' => 'USD',
        ]);
        $foreignCustomer = Customer::create([
            'company_id' => $otherCompany->id, 'branch_id' => null,
            'name' => 'Foreign Cust', 'code' => 'FC-'.uniqid(),
        ]);
        $contact->update(['customer_id' => $foreignCustomer->id]);
        $this->makeSale($otherCompany, ['customer_id' => $foreignCustomer->id]);

        CrmContactLogin::create([
            'contact_id' => $contact->id,
            'username' => 'foreignlink',
            'password' => Hash::make('S3cr!pw1'),
            'is_active' => true,
        ]);
        $this->postJson('crm/api/portal/login', ['username' => 'foreignlink', 'password' => 'S3cr!pw1'])
            ->assertOk();

        $res = $this->getJson('crm/api/portal/ledger');
        $res->assertOk()
            ->assertJsonPath('data.entries', [])
            ->assertJsonPath('data.balance', 0);
    }

    public function test_disabled_portal_login_is_rejected(): void
    {
        [, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);
        CrmContactLogin::create([
            'contact_id' => $contact->id,
            'username' => 'disabled',
            'password' => Hash::make('S3cr!pw1'),
            'is_active' => false,
        ]);

        $this->postJson('crm/api/portal/login', ['username' => 'disabled', 'password' => 'S3cr!pw1'])
            ->assertForbidden();
    }

    // ---------- Reports & settings ----------

    public function test_reports_endpoints(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        CrmSeeder::seedForCompany($company->id);
        $contact = $this->makeContact($company);
        CrmFollowup::create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'title' => 'T',
            'start_datetime' => now(),
            'status' => 'completed',
            'type' => 'lead_followup',
            'assigned_to' => $user->id,
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)->getJson('crm/api/reports/followup-matrix')->assertOk()
            ->assertJsonFragment(['name' => $user->name]);
        $this->actingAs($user)->getJson('crm/api/reports/conversion-by-source')->assertOk();
        $this->actingAs($user)->getJson('crm/api/reports/pipeline')->assertOk()
            ->assertJsonFragment(['stage_name' => 'New']);
    }

    public function test_settings_roundtrip_hides_secrets(): void
    {
        [$user] = $this->setupCompanyScope();

        $this->actingAs($user)->putJson('crm/api/settings', [
            'auto_assign_leads' => true,
            'assignment_mode' => 'least_loaded',
            'sms_gateway_config' => ['url' => 'https://sms.example/send', 'api_key' => 'supersecret'],
        ])->assertOk();

        $res = $this->actingAs($user)->getJson('crm/api/settings');
        $res->assertOk();
        $this->assertTrue((bool) $res->json('data.auto_assign_leads'));
        // Secrets never echo back.
        $this->assertStringNotContainsString('supersecret', $res->getContent());
    }

    public function test_dashboard_endpoint(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        CrmSeeder::seedForCompany($company->id);
        $this->makeContact($company);

        $res = $this->actingAs($user)->getJson('crm/api/dashboard');
        $res->assertOk();
        $this->assertEquals(1, $res->json('data.totals.leads'));
        $this->assertNotEmpty($res->json('data.pipeline'));
    }

    public function test_unauthenticated_requests_rejected(): void
    {
        $this->setupCompanyScope();
        $this->getJson('crm/api/contacts')->assertUnauthorized();
        $this->getJson('crm/api/dashboard')->assertUnauthorized();
    }

    // ---------- C1: export permission, audit + PII masking ----------

    public function test_contact_export_requires_crm_export_and_is_audited(): void
    {
        [, $company] = $this->setupCompanyScope();

        // Generic export.view alone is not enough for PII exports.
        $staff = $this->makeStaff($company, ['crm.view', 'export.view']);
        $this->actingAs($staff)->getJson('crm/api/contacts?export=json')->assertForbidden();

        // crm.export holder gets a masked export and an audit row.
        // Without crm.view_all the export is scoped to their own
        // pipeline — the contact is assigned to them for this fixture.
        $exporter = $this->makeStaff($company, ['crm.view', 'export.view', 'crm.export']);
        $this->makeContact($company, ['assigned_to' => $exporter->id]);
        $res = $this->actingAs($exporter)->getJson('crm/api/contacts?export=json');
        $res->assertOk();
        $body = $res->streamedContent();
        $this->assertStringContainsString('ja***@example.com', $body);
        $this->assertStringNotContainsString('jane@example.com', $body);
        $this->assertStringNotContainsString('0712000000', $body);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_contact',
            'action' => 'exported',
        ]);
    }

    // ---------- C2: guarded contact deletion ----------

    public function test_contact_delete_requires_dedicated_permission_and_reason(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);

        // crm.leads.manage alone cannot erase a contact.
        $staff = $this->makeStaff($company, ['crm.view', 'crm.leads.manage']);
        $this->actingAs($staff)->deleteJson("crm/api/contacts/{$contact->id}", ['reason' => 'duplicate'])
            ->assertForbidden();

        // Even a permitted user needs a reason.
        $this->actingAs($user)->deleteJson("crm/api/contacts/{$contact->id}")
            ->assertUnprocessable();

        $this->actingAs($user)->deleteJson("crm/api/contacts/{$contact->id}", [
            'reason' => 'entered twice by mistake',
        ])->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_contact',
            'action' => 'deleted',
        ]);
    }

    public function test_contact_with_history_cannot_be_deleted(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);
        CrmFollowup::create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'title' => 'Call',
            'start_datetime' => now(),
            'status' => 'scheduled',
            'type' => 'lead_followup',
            'assigned_to' => $user->id,
            'created_by' => $user->id,
        ]);

        $res = $this->actingAs($user)->deleteJson("crm/api/contacts/{$contact->id}", ['reason' => 'cleanup']);
        $res->assertUnprocessable();
        $this->assertStringContainsString('inactive', $res->json('message'));
        $this->assertDatabaseHas('crm_leads_and_customers', ['id' => $contact->id]);
        $this->assertDatabaseHas('crm_followups', ['contact_id' => $contact->id]);
    }

    // ---------- C3: portal lockout + session invalidation ----------

    public function test_portal_account_locks_after_repeated_failures(): void
    {
        [, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);
        $login = CrmContactLogin::create([
            'contact_id' => $contact->id,
            'username' => 'lockme',
            'password' => \Illuminate\Support\Facades\Hash::make('R1ght!p'),
            'is_active' => true,
            'failed_attempts' => 9, // one more failure trips the lock
        ]);

        $this->postJson('crm/api/portal/login', ['username' => 'lockme', 'password' => 'wrong'])
            ->assertUnprocessable();

        $login->refresh();
        $this->assertNotNull($login->locked_until);
        $this->assertTrue($login->locked_until->isFuture());

        // Even the correct password is refused while locked.
        $this->postJson('crm/api/portal/login', ['username' => 'lockme', 'password' => 'R1ght!p'])
            ->assertStatus(429);
    }

    public function test_portal_session_dies_when_password_changes(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);
        $login = CrmContactLogin::create([
            'contact_id' => $contact->id,
            'username' => 'sessuser',
            'password' => \Illuminate\Support\Facades\Hash::make('Old!p12'),
            'is_active' => true,
            'password_changed_at' => now()->subDay(),
        ]);

        $this->postJson('crm/api/portal/login', ['username' => 'sessuser', 'password' => 'Old!p12'])
            ->assertOk();
        $this->getJson('crm/api/portal/me')->assertOk();

        // An admin resetting the password kills the live portal session.
        $this->actingAs($admin)->putJson("crm/api/contact-logins/{$login->id}", [
            'password' => 'N3w!Sec1',
        ])->assertOk();

        $this->getJson('crm/api/portal/me')->assertForbidden();
    }

    public function test_portal_login_store_autogenerates_password(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);

        $res = $this->actingAs($user)->postJson('crm/api/contact-logins', [
            'contact_id' => $contact->id,
            'username' => 'genuser',
        ]);
        $res->assertCreated();

        $password = $res->json('generated_password');
        $this->assertNotEmpty($password);
        $this->assertGreaterThanOrEqual(14, strlen($password));

        // The generated credential actually logs in.
        $this->postJson('crm/api/portal/login', ['username' => 'genuser', 'password' => $password])
            ->assertOk();
    }

    // ---------- C4: gateway URL validation + secret encryption + audit ----------

    public function test_sms_gateway_url_requires_https_for_public_endpoints(): void
    {
        [$user] = $this->setupCompanyScope();

        // Public IP literal over plain HTTP → refused (PII to an open wire).
        $this->actingAs($user)->putJson('crm/api/settings', [
            'sms_gateway_config' => ['url' => 'http://8.8.8.8/send'],
        ])->assertUnprocessable();

        // Same endpoint over HTTPS → allowed.
        $this->actingAs($user)->putJson('crm/api/settings', [
            'sms_gateway_config' => ['url' => 'https://8.8.8.8/send'],
        ])->assertOk();

        // Cloud metadata/link-local addresses are always refused.
        $this->actingAs($user)->putJson('crm/api/settings', [
            'sms_gateway_config' => ['url' => 'http://169.254.169.254/latest/meta-data'],
        ])->assertUnprocessable();

        // LAN appliance over HTTP is allowed (on-prem SMS gateways).
        $this->actingAs($user)->putJson('crm/api/settings', [
            'sms_gateway_config' => ['url' => 'http://192.168.1.50:8080/send'],
        ])->assertOk();
    }

    public function test_gateway_secrets_are_encrypted_and_settings_audited(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $this->actingAs($user)->putJson('crm/api/settings', [
            'sms_gateway_config' => ['url' => 'https://8.8.8.8/send', 'api_key' => 'plaintext-key'],
        ])->assertOk();

        $stored = \Modules\Crm\Models\CrmSetting::withoutGlobalScopes()
            ->where('company_id', $company->id)->first();
        $storedKey = $stored->sms_gateway_config['api_key'];
        $this->assertNotEquals('plaintext-key', $storedKey);
        $this->assertEquals('plaintext-key', \Illuminate\Support\Facades\Crypt::decryptString($storedKey));

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_settings',
            'action' => 'updated',
        ]);

        // The audit snapshot must never contain the secret in any form.
        $log = \App\Models\HRMbot\AuditLog::where('module', 'crm_settings')->latest('id')->first();
        $this->assertStringNotContainsString('plaintext-key', json_encode($log->new_values));
        $this->assertStringNotContainsString($storedKey, json_encode($log->new_values));
    }

    // ---------- C5: consent + unsubscribe ----------

    public function test_campaign_skips_non_opted_and_unsubscribed_contacts(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        [, $company] = $this->setupCompanyScope();
        $this->makeContact($company, ['email' => 'yes@example.com']);
        $this->makeContact($company, ['email' => 'no@example.com', 'marketing_opt_in' => false]);
        $this->makeContact($company, ['email' => 'stop@example.com', 'unsubscribed_at' => now()]);

        $campaign = CrmCampaign::create([
            'company_id' => $company->id,
            'name' => 'Consent check',
            'campaign_type' => 'email',
            'target_type' => 'all_leads',
            'subject' => 'S',
            'message_body' => 'M',
            'status' => 'processing',
        ]);

        $queued = (new CampaignDispatchService)->enqueue($campaign);
        $this->assertEquals(1, $queued);
        $this->assertDatabaseHas('crm_campaign_logs', ['recipient_address' => 'yes@example.com']);
        $this->assertDatabaseMissing('crm_campaign_logs', ['recipient_address' => 'no@example.com']);
        $this->assertDatabaseMissing('crm_campaign_logs', ['recipient_address' => 'stop@example.com']);
    }

    public function test_unsubscribe_endpoint_is_prefetch_safe_and_works(): void
    {
        [, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company, ['marketing_opt_in' => true]);

        // Unknown token → friendly invalid page, no state change.
        $this->get('/crm/unsubscribe/'.str_repeat('x', 40))->assertOk()->assertSee('not valid');

        // GET only confirms — never mutates (link scanners can't unsubscribe).
        $this->get("/crm/unsubscribe/{$contact->unsubscribe_token}")
            ->assertOk()->assertSee('Unsubscribe from marketing');
        $this->assertNull($contact->fresh()->unsubscribed_at);

        // POST performs the opt-out.
        $this->post("/crm/unsubscribe/{$contact->unsubscribe_token}")
            ->assertOk()->assertSee('Unsubscribed');

        $contact->refresh();
        $this->assertNotNull($contact->unsubscribed_at);
        $this->assertFalse((bool) $contact->marketing_opt_in);
    }

    public function test_staff_can_set_contact_unsubscribed(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company, ['marketing_opt_in' => true]);

        $this->actingAs($user)->putJson("crm/api/contacts/{$contact->id}", [
            'unsubscribed' => true,
        ])->assertOk();

        $contact->refresh();
        $this->assertNotNull($contact->unsubscribed_at);
        $this->assertFalse((bool) $contact->marketing_opt_in);
    }

    // ---------- C6: campaign update auditing ----------

    public function test_campaign_update_is_audited_and_processing_is_immutable(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $campaign = CrmCampaign::create([
            'company_id' => $company->id,
            'name' => 'Scheduled blast',
            'campaign_type' => 'email',
            'target_type' => 'all_leads',
            'subject' => 'S',
            'message_body' => 'Original body',
            'status' => 'scheduled',
            'scheduled_at' => now()->addDay(),
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)->putJson("crm/api/campaigns/{$campaign->id}", [
            'message_body' => 'Changed body',
        ])->assertOk();

        $audit = \App\Models\HRMbot\AuditLog::where('module', 'crm_campaign')
            ->where('action', 'updated')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertEquals('Original body', $audit->old_values['message_body']);
        $this->assertEquals('Changed body', $audit->new_values['message_body']);

        // A launched campaign is immutable — no silent content swaps.
        $campaign->update(['status' => 'processing']);
        $this->actingAs($user)->putJson("crm/api/campaigns/{$campaign->id}", [
            'message_body' => 'sneaky swap',
        ])->assertUnprocessable();
    }

    // ---------- C7: delivery-record preservation ----------

    public function test_campaign_delete_only_draft_and_scheduled_cancellable(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);

        $campaign = CrmCampaign::create([
            'company_id' => $company->id,
            'name' => 'Scheduled blast',
            'campaign_type' => 'email',
            'target_type' => 'all_leads',
            'subject' => 'S',
            'message_body' => 'M',
            'status' => 'scheduled',
            'scheduled_at' => now()->addHour(),
            'created_by' => $user->id,
        ]);
        \Modules\Crm\Models\CrmCampaignLog::create([
            'company_id' => $company->id,
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'recipient_address' => 'jane@example.com',
            'delivery_status' => 'pending',
        ]);

        // A scheduled campaign can't be deleted outright.
        $this->actingAs($user)->deleteJson("crm/api/campaigns/{$campaign->id}")
            ->assertUnprocessable();

        // Cancel returns it to draft and discards the pending queue.
        $this->actingAs($user)->postJson("crm/api/campaigns/{$campaign->id}/cancel")
            ->assertOk();
        $this->assertEquals('draft', $campaign->fresh()->status);
        $this->assertDatabaseMissing('crm_campaign_logs', ['campaign_id' => $campaign->id]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_campaign',
            'action' => 'cancelled',
        ]);

        // Draft → deletable.
        $this->actingAs($user)->deleteJson("crm/api/campaigns/{$campaign->id}")
            ->assertOk();

        // A completed campaign is the delivery record — never deletable.
        $done = CrmCampaign::create([
            'company_id' => $company->id,
            'name' => 'Sent blast',
            'campaign_type' => 'email',
            'target_type' => 'all_leads',
            'subject' => 'S',
            'message_body' => 'M',
            'status' => 'completed',
            'created_by' => $user->id,
        ]);
        \Modules\Crm\Models\CrmCampaignLog::create([
            'company_id' => $company->id,
            'campaign_id' => $done->id,
            'contact_id' => $contact->id,
            'recipient_address' => 'jane@example.com',
            'delivery_status' => 'sent',
            'sent_at' => now(),
        ]);

        $this->actingAs($user)->deleteJson("crm/api/campaigns/{$done->id}")
            ->assertUnprocessable();
        $this->assertDatabaseHas('crm_campaign_logs', ['campaign_id' => $done->id]);
    }

    // ---------- C8: proposal send throttle ----------

    public function test_proposal_send_is_rate_limited(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);
        $proposal = CrmProposal::create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'subject' => 'Offer',
            'body' => '<p>Hi</p>',
            'status' => 'draft',
            'created_by' => $user->id,
        ]);

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)->postJson("crm/api/proposals/{$proposal->id}/send")
                ->assertOk();
        }

        $this->actingAs($user)->postJson("crm/api/proposals/{$proposal->id}/send")
            ->assertStatus(429);
    }

    // ---------- C9: secret bags encrypted + endpoint URL validated ----------

    public function test_gateway_secret_bags_encrypted_and_endpoint_validated(): void
    {
        [$user] = $this->setupCompanyScope();

        // The UI's 'endpoint' key gets the same URL policy as 'url' —
        // cloud metadata addresses are refused.
        $this->actingAs($user)->putJson('crm/api/settings', [
            'sms_gateway_config' => ['endpoint' => 'http://169.254.169.254/latest'],
        ])->assertUnprocessable();

        $this->actingAs($user)->putJson('crm/api/settings', [
            'sms_gateway_config' => [
                'endpoint' => 'https://sms.example/send',
                'api_key' => 'key-secret',
                'headers' => ['Authorization' => 'Bearer hdr-secret', 'X-Team' => 'sales'],
                'extra_params' => ['api_key' => 'param-secret', 'route' => '1'],
            ],
        ])->assertOk();

        $stored = \Modules\Crm\Models\CrmSetting::withoutGlobalScopes()->first()->sms_gateway_config;
        $json = json_encode($stored);
        // Secrets are ciphertext at rest — nothing readable in the row.
        $this->assertStringNotContainsString('key-secret', $json);
        $this->assertStringNotContainsString('hdr-secret', $json);
        $this->assertStringNotContainsString('param-secret', $json);
        // Non-secret fields stay plaintext.
        $this->assertEquals('sales', $stored['headers']['X-Team']);
        $this->assertEquals('1', $stored['extra_params']['route']);
        // And everything decrypts for the dispatcher.
        $this->assertEquals('key-secret', \Illuminate\Support\Facades\Crypt::decryptString($stored['api_key']));
        $this->assertEquals('Bearer hdr-secret', \Illuminate\Support\Facades\Crypt::decryptString($stored['headers']['Authorization']));
        $this->assertEquals('param-secret', \Illuminate\Support\Facades\Crypt::decryptString($stored['extra_params']['api_key']));

        // show() blanks secret-named bag entries too.
        $res = $this->actingAs($user)->getJson('crm/api/settings');
        $this->assertStringNotContainsString('hdr-secret', $res->getContent());
        $this->assertStringNotContainsString('param-secret', $res->getContent());

        // Saving again with blanked secrets preserves the stored ciphertext.
        $this->actingAs($user)->putJson('crm/api/settings', [
            'sms_gateway_config' => [
                'endpoint' => 'https://sms.example/send',
                'headers' => ['Authorization' => '', 'X-Team' => 'sales'],
            ],
        ])->assertOk();
        $restored = \Modules\Crm\Models\CrmSetting::withoutGlobalScopes()->first()->sms_gateway_config;
        $this->assertEquals('Bearer hdr-secret', \Illuminate\Support\Facades\Crypt::decryptString($restored['headers']['Authorization']));
    }

    // ---------- C11: assigned-only visibility tier ----------

    public function test_crm_view_without_view_all_sees_only_own_contacts(): void
    {
        [, $company] = $this->setupCompanyScope();

        $staff = $this->makeStaff($company, ['crm.view', 'crm.leads.manage']);
        $manager = $this->makeStaff($company, ['crm.view', 'crm.leads.manage', 'crm.view_all']);
        $other = User::factory()->create();

        $foreign = $this->makeContact($company, ['assigned_to' => $other->id, 'created_by' => $other->id]);
        $assigned = $this->makeContact($company, ['assigned_to' => $staff->id]);
        $selfMade = $this->makeContact($company, ['created_by' => $staff->id]);

        // Index shows only the user's own pipeline.
        $ids = collect($this->actingAs($staff)->getJson('crm/api/contacts')->json('data'))->pluck('id');
        $this->assertContains($assigned->id, $ids);
        $this->assertContains($selfMade->id, $ids);
        $this->assertNotContains($foreign->id, $ids);

        // Direct access 404s — the contact's existence isn't leaked.
        $this->actingAs($staff)->getJson("crm/api/contacts/{$foreign->id}")->assertNotFound();
        $this->actingAs($staff)->putJson("crm/api/contacts/{$foreign->id}", ['first_name' => 'X'])->assertNotFound();
        $this->actingAs($staff)->getJson("crm/api/contacts/{$assigned->id}")->assertOk();

        // The same tier applies to exports and contact-logins — PII
        // can't be read around the contacts gate.
        $this->makeStaff($company, ['crm.view', 'crm.export']); // sanity fixture
        $ids = collect($this->actingAs($manager)->getJson('crm/api/contacts')->json('data'))->pluck('id');
        $this->assertContains($foreign->id, $ids);
    }

    // ---------- C12: duplicate detection on create ----------

    public function test_contact_create_warns_on_normalized_duplicates(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $this->makeContact($company, ['email' => 'Dup@Test.com', 'mobile' => '0712-345678']);

        // Same email, different case.
        $res = $this->actingAs($user)->postJson('crm/api/contacts', [
            'type' => 'lead', 'first_name' => 'Dupe', 'email' => 'dup@test.com',
        ]);
        $res->assertCreated();
        $this->assertNotEmpty($res->json('duplicates'));

        // Same phone, different formatting.
        $res = $this->actingAs($user)->postJson('crm/api/contacts', [
            'type' => 'lead', 'first_name' => 'Phone', 'mobile' => '0712 345 678',
        ]);
        $res->assertCreated();
        $this->assertNotEmpty($res->json('duplicates'));

        // A genuinely new contact carries no warning.
        $res = $this->actingAs($user)->postJson('crm/api/contacts', [
            'type' => 'lead', 'first_name' => 'Unique',
        ]);
        $res->assertCreated();
        $this->assertEmpty($res->json('duplicates'));
    }

    // ---------- C13/C14: bounded text + array inputs ----------

    public function test_campaign_message_and_filter_bounds(): void
    {
        [$user] = $this->setupCompanyScope();

        // A ~5k-char blast is ~31 SMS segments — beyond that, refuse.
        $this->actingAs($user)->postJson('crm/api/campaigns', [
            'name' => 'Big', 'campaign_type' => 'sms', 'target_type' => 'all_leads',
            'message_body' => str_repeat('x', 5001),
        ])->assertUnprocessable();

        // An unbounded custom-group id list is a memory/DoS vector.
        $this->actingAs($user)->postJson('crm/api/campaigns', [
            'name' => 'Huge', 'campaign_type' => 'sms', 'target_type' => 'custom_group',
            'message_body' => 'ok',
            'target_filter' => ['contact_ids' => range(1, 5001)],
        ])->assertUnprocessable();

        $this->actingAs($user)->postJson('crm/api/campaigns', [
            'name' => 'Fine', 'campaign_type' => 'sms', 'target_type' => 'custom_group',
            'message_body' => 'ok',
            'target_filter' => ['contact_ids' => range(1, 100)],
        ])->assertCreated();
    }

    // ---------- C15: metadata + portal-auth audit coverage ----------

    public function test_metadata_mutations_are_audited(): void
    {
        [$user] = $this->setupCompanyScope();

        $id = $this->actingAs($user)->postJson('crm/api/sources', ['name' => 'AuditSrc'])->json('data.id');
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_metadata', 'action' => 'created',
            'subject_type' => 'CrmSource', 'subject_id' => $id,
        ]);

        $this->actingAs($user)->putJson("crm/api/sources/{$id}", ['name' => 'AuditSrc2'])->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_metadata', 'action' => 'updated',
            'subject_type' => 'CrmSource', 'subject_id' => $id,
        ]);

        $this->actingAs($user)->deleteJson("crm/api/sources/{$id}")->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_metadata', 'action' => 'deleted',
            'subject_type' => 'CrmSource', 'subject_id' => $id,
        ]);
    }

    public function test_portal_auth_events_are_audited(): void
    {
        [, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);
        CrmContactLogin::create([
            'contact_id' => $contact->id,
            'username' => 'audituser',
            'password' => Hash::make('C0r!p12'),
            'is_active' => true,
        ]);

        $this->postJson('crm/api/portal/login', ['username' => 'audituser', 'password' => 'wrong'])
            ->assertUnprocessable();
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_portal', 'action' => 'login_failed',
            'subject_name' => 'audituser',
        ]);

        $this->postJson('crm/api/portal/login', ['username' => 'audituser', 'password' => 'C0r!p12'])
            ->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_portal', 'action' => 'login_success',
            'subject_name' => 'audituser',
        ]);
    }

    /** Portal contacts aren't Auth users — the core per-user ceiling skips
     *  them, so the portal group carries its own contact-keyed limiter, and
     *  the PDF route a tighter one on top. */
    public function test_portal_data_endpoints_are_rate_limited(): void
    {
        [, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);
        CrmContactLogin::create([
            'contact_id' => $contact->id, 'username' => 'ratelimited',
            'password' => Hash::make('S3cr!pw1'), 'is_active' => true,
        ]);
        $this->postJson('crm/api/portal/login', ['username' => 'ratelimited', 'password' => 'S3cr!pw1'])
            ->assertOk();

        $this->getJson('crm/api/portal/me')->assertOk()->assertHeader('X-RateLimit-Limit', '60');

        // PDF: 10/min — the 11th render is refused whatever the outcome
        // of the first ten (an unknown id 404s but still spends budget).
        for ($i = 0; $i < 10; $i++) {
            $this->assertNotSame(429, $this->getJson('crm/api/portal/invoices/999999/pdf')->getStatusCode());
        }
        $this->getJson('crm/api/portal/invoices/999999/pdf')->assertStatus(429);

        // The general portal budget is separate and still has headroom.
        $this->getJson('crm/api/portal/me')->assertOk();
    }

    // ---------- C16: portal hides unposted invoices ----------

    public function test_portal_invoices_only_show_completed_sales(): void
    {
        [, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company, ['type' => 'customer']);
        $customer = Customer::create([
            'company_id' => $company->id, 'branch_id' => null,
            'name' => 'Portal Cust', 'code' => 'PC-'.uniqid(),
        ]);
        $contact->update(['customer_id' => $customer->id]);
        CrmContactLogin::create([
            'contact_id' => $contact->id, 'username' => 'invuser',
            'password' => Hash::make('S3cr!pw1'), 'is_active' => true,
        ]);

        $posted = $this->makeSale($company, ['customer_id' => $customer->id]);
        $draft = $this->makeSale($company, ['customer_id' => $customer->id, 'status' => 'DRAFT']);

        $this->postJson('crm/api/portal/login', ['username' => 'invuser', 'password' => 'S3cr!pw1'])->assertOk();

        $ids = collect($this->getJson('crm/api/portal/invoices')->json('data'))->pluck('id');
        $this->assertContains($posted->id, $ids);
        $this->assertNotContains($draft->id, $ids);

        // A draft id isn't addressable directly either — same for its PDF.
        $this->getJson("crm/api/portal/invoices/{$draft->id}")->assertNotFound();
        $this->getJson("crm/api/portal/invoices/{$draft->id}/pdf")->assertNotFound();
        $this->getJson("crm/api/portal/invoices/{$posted->id}")->assertOk();
    }

    // ---------- C18: fail-closed audit writes ----------

    public function test_failed_audit_write_rolls_back_the_mutation(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);

        // The audit sink is down — writes must roll back, not commit
        // silently without a trail.
        \App\Models\HRMbot\AuditLog::creating(fn () => throw new \RuntimeException('audit sink down'));

        $this->actingAs($user)->postJson('crm/api/contacts', [
            'type' => 'lead', 'first_name' => 'Rollback',
        ]);
        $this->assertDatabaseMissing('crm_leads_and_customers', ['first_name' => 'Rollback']);

        $this->actingAs($user)->putJson("crm/api/contacts/{$contact->id}", ['first_name' => 'Changed']);
        $this->assertEquals('Jane', $contact->fresh()->first_name);
    }

    // ---------- C19: retention / anonymization ----------

    public function test_anonymize_contacts_strips_pii_and_preserves_records(): void
    {
        [, $company] = $this->setupCompanyScope();
        \Modules\Crm\Models\CrmSetting::forCompany($company->id)
            ->update(['contact_retention_days' => 30]);

        $old = $this->makeContact($company, ['contact_status' => 'inactive']);
        $recent = $this->makeContact($company, ['contact_status' => 'inactive']);
        $customer = Customer::create([
            'company_id' => $company->id, 'branch_id' => null,
            'name' => 'Linked Cust', 'code' => 'LC-'.uniqid(),
        ]);
        $linked = $this->makeContact($company, ['contact_status' => 'inactive', 'customer_id' => $customer->id]);

        CrmContactLogin::create([
            'contact_id' => $old->id, 'username' => 'olduser',
            'password' => Hash::make('X!pass12'), 'is_active' => true,
        ]);
        $campaign = CrmCampaign::create([
            'company_id' => $company->id, 'name' => 'Old Blast', 'campaign_type' => 'email',
            'target_type' => 'all_leads', 'subject' => 'Hi', 'message_body' => 'x',
            'status' => 'completed', 'created_by' => 1,
        ]);
        $delivery = CrmCampaignLog::create([
            'company_id' => $company->id, 'campaign_id' => $campaign->id,
            'contact_id' => $old->id, 'recipient_address' => 'jane@example.com',
            'delivery_status' => 'sent', 'sent_at' => now()->subDays(40),
        ]);

        // Age the two stale contacts past the window (Eloquent would
        // overwrite updated_at, so stamp it through the query builder).
        \DB::table('crm_leads_and_customers')
            ->whereIn('id', [$old->id, $linked->id])
            ->update(['updated_at' => now()->subDays(60)]);

        $this->artisan('crm:anonymize-contacts')->assertSuccessful();

        $old->refresh();
        $this->assertNull($old->email);
        $this->assertNull($old->mobile);
        $this->assertNull($old->tax_number);
        $this->assertEquals('Anonymized', $old->first_name);
        $this->assertNotNull($old->anonymized_at);
        $this->assertNotNull($old->pii_hash);
        $this->assertFalse($old->marketing_opt_in);

        // Portal access is dead, but the login row survives for audit.
        $login = $old->portalLogin()->withoutGlobalScopes()->first();
        $this->assertFalse($login->is_active);
        $this->assertStringStartsWith('deleted_', $login->username);
        $this->postJson('crm/api/portal/login', ['username' => $login->username, 'password' => 'X!pass12'])
            ->assertUnprocessable();

        // Delivery evidence survives; the recipient address does not.
        $this->assertEquals('[anonymized]', $delivery->fresh()->recipient_address);

        // Recently-inactive and financially-linked contacts are untouched.
        $this->assertEquals('jane@example.com', $recent->fresh()->email);
        $this->assertEquals('jane@example.com', $linked->fresh()->email);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_contact', 'action' => 'anonymized', 'subject_id' => $old->id,
        ]);
    }

    // ---------- C20: per-contact daily frequency cap ----------

    public function test_campaign_dispatch_respects_daily_frequency_cap(): void
    {
        [, $company] = $this->setupCompanyScope();
        Mail::fake();
        $contact = $this->makeContact($company);

        $campaign = CrmCampaign::create([
            'company_id' => $company->id, 'name' => 'Blast', 'campaign_type' => 'email',
            'target_type' => 'all_leads', 'subject' => 'Hi', 'message_body' => 'Body',
            'status' => 'processing', 'created_by' => 1,
        ]);

        // Three messages already delivered today — the cap is reached.
        for ($i = 0; $i < 3; $i++) {
            CrmCampaignLog::create([
                'company_id' => $company->id, 'campaign_id' => $campaign->id,
                'contact_id' => $contact->id, 'recipient_address' => $contact->email,
                'delivery_status' => 'sent', 'sent_at' => now(),
            ]);
        }
        $pending = CrmCampaignLog::create([
            'company_id' => $company->id, 'campaign_id' => $campaign->id,
            'contact_id' => $contact->id, 'recipient_address' => $contact->email,
            'delivery_status' => 'pending',
        ]);

        (new CampaignDispatchService)->dispatchPending();

        $pending->refresh();
        $this->assertEquals('failed', $pending->delivery_status);
        $this->assertEquals('frequency_cap', $pending->error_message);
        Mail::assertNothingSent();
    }

    // ---------- C1: server-side package gating ----------

    public function test_package_excluded_tenant_cannot_call_crm_api(): void
    {
        [, $company] = $this->setupCompanyScope();
        $viewer = $this->makeStaff($company, ['crm.view']);

        // C1 — the Superadmin bridge filters the nav/enabled list, but
        // granted crm.* codes still resolved server-side. The middleware
        // now consults the same binding (filterEnabled contract).
        app()->instance('superadmin.gating', new class {
            public function filterEnabled(array $names, ?int $companyId): array
            {
                return array_values(array_diff($names, ['Crm']));
            }
        });

        $this->actingAs($viewer)->getJson('crm/api/contacts')
            ->assertForbidden()
            ->assertJsonPath('message', 'The CRM module is not enabled for this company.');

        // Tenant-level exclusion applies to admins too — the gate runs
        // before the isAdmin() permission bypass.
        [$admin] = [$this->makeStaff($company, [])];
        $admin->role = 'admin';
        $admin->save();
        $this->actingAs($admin)->getJson('crm/api/contacts')->assertForbidden();
    }

    public function test_package_included_tenant_keeps_access(): void
    {
        [, $company] = $this->setupCompanyScope();
        $viewer = $this->makeStaff($company, ['crm.view']);

        app()->instance('superadmin.gating', new class {
            public function filterEnabled(array $names, ?int $companyId): array
            {
                return $names; // Crm included in the package
            }
        });

        $this->actingAs($viewer)->getJson('crm/api/contacts')->assertOk();
    }

    // ---------- C4: dashboard assigned-only tier ----------

    public function test_dashboard_respects_assigned_only_tier(): void
    {
        [, $company] = $this->setupCompanyScope();
        CrmSeeder::seedForCompany($company->id);

        $staff = $this->makeStaff($company, ['crm.view']);
        $other = User::factory()->create();

        // Own contact + one foreign contact.
        $this->makeContact($company, ['assigned_to' => $staff->id]);
        $this->makeContact($company, ['assigned_to' => $other->id, 'created_by' => $other->id]);

        $res = $this->actingAs($staff)->getJson('crm/api/dashboard');
        $res->assertOk();
        // Only the staff member's own lead counts — previously company-wide.
        $this->assertEquals(1, $res->json('data.totals.leads'));
    }

    // ---------- C5: idempotent creates ----------

    public function test_contact_create_is_idempotent(): void
    {
        [$user] = $this->setupCompanyScope();
        $payload = [
            'type' => 'lead', 'first_name' => 'Idem', 'email' => 'idem@test',
            'client_request_id' => 'req-idem-1',
        ];

        $first = $this->actingAs($user)->postJson('crm/api/contacts', $payload)->assertCreated();
        $second = $this->actingAs($user)->postJson('crm/api/contacts', $payload)
            ->assertOk()->assertJsonPath('replayed', true);

        $this->assertEquals($first->json('data.id'), $second->json('data.id'));
        $this->assertEquals(1, CrmContact::withoutGlobalScopes()
            ->where('client_request_id', 'req-idem-1')->count());
        $this->assertEquals(1, \App\Models\HRMbot\AuditLog::where('module', 'crm_contact')
            ->where('action', 'created')->count());
    }

    public function test_recurring_followup_create_is_idempotent(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $contact = $this->makeContact($company);
        $payload = [
            'contact_id' => $contact->id,
            'title' => 'Call', 'start_datetime' => now()->addDay()->toDateTimeString(),
            'type' => 'lead_followup',
            'is_recurring' => true, 'recurrence_interval' => 1, 'recurrence_type' => 'weeks',
            'client_request_id' => 'req-fu-1',
        ];

        $first = $this->actingAs($user)->postJson('crm/api/followups', $payload)->assertCreated();
        $second = $this->actingAs($user)->postJson('crm/api/followups', $payload)
            ->assertOk()->assertJsonPath('replayed', true);

        $this->assertEquals($first->json('data.id'), $second->json('data.id'));
        // One keyed parent + the materialized (unkeyed) recurrences — the
        // key never multiplies across occurrences.
        $this->assertEquals(1, CrmFollowup::withoutGlobalScopes()
            ->where('client_request_id', 'req-fu-1')->count());
        $this->assertGreaterThan(1, CrmFollowup::withoutGlobalScopes()
            ->where('contact_id', $contact->id)->count());
    }
}
