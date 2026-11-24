<?php

namespace Modules\Crm\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Crm\Jobs\SendProposalEmail;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmFollowup;
use Modules\Crm\Models\CrmProposal;
use Modules\Crm\Support\ProposalAttachment;
use Tests\TestCase;

/**
 * Branch-assignment and file-boundary enforcement:
 *  - writes accepting branch_id must be inside the user's assigned
 *    branches (company-scoped exists rules are not enough)
 *  - raw report queries must not aggregate foreign-branch rows
 *  - proposal attachments must live on the private disk, survive
 *    only under the proposal-attachments prefix, and be reachable
 *    only through the tenant-scoped download endpoint
 */
class CrmBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        return Company::create([
            'name' => 'Test Company',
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
     * role 'admin' clears the crm.permission middleware; branch_user
     * rows make the user branch-restricted inside the company. No
     * branch rows → company-level (unrestricted) member.
     */
    private function makeUser(Company $company, array $branches = []): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        if ($branches) {
            $user->branches()->attach(collect($branches)->pluck('id'));
        }

        return $user;
    }

    private function makeContact(Company $company, array $attrs = []): CrmContact
    {
        return CrmContact::withoutGlobalScopes()->create(array_merge([
            'company_id' => $company->id,
            'type' => 'lead',
            'contact_status' => 'active',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane@example.com',
        ], $attrs));
    }

    private function asCompany(User $user, Company $company, ?int $sessionBranch = null): self
    {
        $session = ['current_company_id' => $company->id];
        if ($sessionBranch) {
            $session['current_branch_id'] = $sessionBranch;
        }

        return $this->actingAs($user)->withSession($session);
    }

    // ---------------- contact branch writes ----------------

    public function test_restricted_user_cannot_create_contact_at_foreign_branch(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $foreign = $this->makeBranch($company, 'Foreign');
        $user = $this->makeUser($company, [$own]);

        $this->asCompany($user, $company)->postJson('crm/api/contacts', [
            'type' => 'lead',
            'first_name' => 'Sneaky',
            'branch_id' => $foreign->id,
        ])->assertForbidden();

        $this->assertDatabaseMissing('crm_leads_and_customers', ['branch_id' => $foreign->id]);
    }

    // ---------------- template audit coverage (C6) ----------------

    public function test_template_crud_writes_audit_rows(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeUser($company);

        $created = $this->asCompany($user, $company)->postJson('crm/api/proposal-templates', [
            'subject' => 'Welcome pack',
            'body' => 'Hi {contact_name}',
        ])->assertCreated()->json('data.id');

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_proposal_template',
            'action' => 'created',
            'subject_type' => 'CrmProposalTemplate',
            'subject_id' => $created,
            'company_id' => $company->id,
        ]);

        $this->asCompany($user, $company)->putJson("crm/api/proposal-templates/{$created}", [
            'subject' => 'Welcome pack v2',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_proposal_template',
            'action' => 'updated',
            'subject_id' => $created,
        ]);

        $this->asCompany($user, $company)->deleteJson("crm/api/proposal-templates/{$created}")
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_proposal_template',
            'action' => 'deleted',
            'subject_id' => $created,
        ]);
    }

    public function test_restricted_user_can_create_contact_at_own_branch(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $user = $this->makeUser($company, [$own]);

        $this->asCompany($user, $company)->postJson('crm/api/contacts', [
            'type' => 'lead',
            'first_name' => 'Legit',
            'branch_id' => $own->id,
        ])->assertCreated();
    }

    public function test_restricted_user_cannot_create_company_level_contact(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $foreign = $this->makeBranch($company, 'Foreign');
        // Restricted to two branches, no session pin — explicit null is a
        // company-level write, and omitting branch_id needs a session pin.
        $user = $this->makeUser($company, [$own, $foreign]);

        $this->asCompany($user, $company)->postJson('crm/api/contacts', [
            'type' => 'lead',
            'first_name' => 'ExplicitNull',
            'branch_id' => null,
        ])->assertForbidden();

        $resp = $this->asCompany($user, $company)->postJson('crm/api/contacts', [
            'type' => 'lead',
            'first_name' => 'NoBranch',
        ]);
        $resp->assertUnprocessable();
        $this->assertTrue($resp->json('branch_required') === true);
    }

    public function test_restricted_user_with_session_branch_creates_at_pinned_branch(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $user = $this->makeUser($company, [$own]);

        $res = $this->asCompany($user, $company, $own->id)->postJson('crm/api/contacts', [
            'type' => 'lead',
            'first_name' => 'Pinned',
        ]);
        $res->assertCreated();
        $this->assertDatabaseHas('crm_leads_and_customers', [
            'id' => $res->json('data.id'),
            'branch_id' => $own->id,
        ]);
    }

    public function test_restricted_user_cannot_move_contact_to_foreign_branch(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $foreign = $this->makeBranch($company, 'Foreign');
        $user = $this->makeUser($company, [$own]);
        $contact = $this->makeContact($company, ['branch_id' => $own->id]);

        $this->asCompany($user, $company)->putJson("crm/api/contacts/{$contact->id}", [
            'branch_id' => $foreign->id,
        ])->assertForbidden();

        $this->assertDatabaseHas('crm_leads_and_customers', [
            'id' => $contact->id,
            'branch_id' => $own->id,
        ]);
    }

    // ---------------- follow-up branch writes ----------------

    public function test_restricted_user_cannot_create_followup_at_foreign_branch(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $foreign = $this->makeBranch($company, 'Foreign');
        $user = $this->makeUser($company, [$own]);
        $contact = $this->makeContact($company, ['branch_id' => $own->id]);

        $this->asCompany($user, $company)->postJson('crm/api/followups', [
            'contact_id' => $contact->id,
            'title' => 'Sneaky call',
            'start_datetime' => now()->addDay()->toDateTimeString(),
            'type' => 'lead_followup',
            'branch_id' => $foreign->id,
        ])->assertForbidden();

        $this->assertDatabaseMissing('crm_followups', ['branch_id' => $foreign->id]);
    }

    public function test_followup_rejects_contact_outside_assigned_branches(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $foreign = $this->makeBranch($company, 'Foreign');
        $user = $this->makeUser($company, [$own]);
        $contact = $this->makeContact($company, ['branch_id' => $foreign->id]);

        $this->asCompany($user, $company, $own->id)->postJson('crm/api/followups', [
            'contact_id' => $contact->id,
            'title' => 'Call',
            'start_datetime' => now()->addDay()->toDateTimeString(),
            'type' => 'lead_followup',
        ])->assertUnprocessable();
    }

    // ---------------- report scoping ----------------

    public function test_followup_matrix_excludes_foreign_branch_rows(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $foreign = $this->makeBranch($company, 'Foreign');
        $user = $this->makeUser($company, [$own]);

        foreach ([$own->id, $foreign->id] as $branchId) {
            CrmFollowup::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'branch_id' => $branchId,
                'contact_id' => $this->makeContact($company)->id,
                'title' => 'Call '.$branchId,
                'start_datetime' => now(),
                'status' => 'scheduled',
                'type' => 'lead_followup',
                'assigned_to' => $user->id,
                'created_by' => $user->id,
            ]);
        }

        $res = $this->asCompany($user, $company)->getJson('crm/api/reports/followup-matrix');
        $res->assertOk();

        $row = collect($res->json('data'))->firstWhere('user_id', $user->id);
        $this->assertEquals(1, (int) $row['total_followups']);
    }

    public function test_followup_matrix_lists_only_company_members(): void
    {
        $company = $this->makeCompany();
        $other = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Main');

        // users.role is global — another tenant's admin must not appear.
        $foreignAdmin = $this->makeUser($other);
        $user = $this->makeUser($company);

        // Branch-only staff (no company_user row) are company members too.
        $branchStaff = User::factory()->create(['role' => 'staff']);
        $branchStaff->branches()->attach($branch->id);

        $res = $this->asCompany($user, $company)->getJson('crm/api/reports/followup-matrix');
        $res->assertOk();

        $ids = collect($res->json('data'))->pluck('user_id')->map(fn ($id) => (int) $id);
        $this->assertTrue($ids->contains($user->id));
        $this->assertTrue($ids->contains($branchStaff->id));
        $this->assertFalse($ids->contains($foreignAdmin->id));
    }

    public function test_auto_assign_never_picks_another_tenants_admin(): void
    {
        $company = $this->makeCompany();
        $other = $this->makeCompany();

        // Created first so it would sit at index 0 of the rotation if the
        // global role = admin predicate leaked it into eligibility.
        $foreignAdmin = $this->makeUser($other);
        $user = $this->makeUser($company);

        \Modules\Crm\Models\CrmSetting::forCompany($company->id)->update([
            'auto_assign_leads' => true,
            'assignment_mode' => 'round_robin',
        ]);

        foreach (['One', 'Two', 'Three'] as $name) {
            $res = $this->asCompany($user, $company)->postJson('crm/api/contacts', [
                'type' => 'lead',
                'first_name' => $name,
            ])->assertCreated();

            $this->assertSame($user->id, (int) $res->json('data.assigned_to'));
        }

        $this->assertDatabaseMissing('crm_leads_and_customers', ['assigned_to' => $foreignAdmin->id]);
    }

    public function test_conversion_by_source_excludes_foreign_branch_contacts(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $foreign = $this->makeBranch($company, 'Foreign');
        $user = $this->makeUser($company, [$own]);

        $source = \Modules\Crm\Models\CrmSource::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'name' => 'Web',
        ]);

        $this->makeContact($company, ['branch_id' => $own->id, 'source_id' => $source->id]);
        $this->makeContact($company, ['branch_id' => $foreign->id, 'source_id' => $source->id]);

        $res = $this->asCompany($user, $company)->getJson('crm/api/reports/conversion-by-source');
        $res->assertOk();

        $row = collect($res->json('data'))->firstWhere('source_id', $source->id);
        $this->assertEquals(1, (int) $row['total_contacts']);
    }

    // ---------------- proposal attachment boundary ----------------

    public function test_upload_rejects_executable_file(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany();
        $user = $this->makeUser($company, []); // unrestricted member

        $this->asCompany($user, $company)->postJson('crm/api/proposal-templates/upload', [
            'file' => UploadedFile::fake()->create('shell.php', 5, 'application/x-php'),
        ])->assertUnprocessable();
    }

    public function test_upload_stores_pdf_on_private_disk(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $company = $this->makeCompany();
        $user = $this->makeUser($company, []);

        $res = $this->asCompany($user, $company)->postJson('crm/api/proposal-templates/upload', [
            'file' => UploadedFile::fake()->create('offer.pdf', 50, 'application/pdf'),
        ]);
        $res->assertCreated();

        $path = $res->json('path');
        $this->assertStringStartsWith(ProposalAttachment::PREFIX, $path);
        Storage::disk('local')->assertExists($path);
        $this->assertArrayNotHasKey('url', $res->json());
    }

    public function test_attachment_paths_reject_traversal_and_foreign_prefixes(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeUser($company, []);
        $contact = $this->makeContact($company);

        $this->asCompany($user, $company)->postJson('crm/api/proposals/send', [
            'contact_id' => $contact->id,
            'subject' => 'Offer',
            'body' => '<p>Hi</p>',
            'attachments' => ['crm/proposal-attachments/../../.env'],
        ])->assertUnprocessable();

        $this->asCompany($user, $company)->postJson('crm/api/proposals/send', [
            'contact_id' => $contact->id,
            'subject' => 'Offer',
            'body' => '<p>Hi</p>',
            'attachments' => ['backups/pay_2026-03-04.sql.gz'],
        ])->assertUnprocessable();
    }

    public function test_send_proposal_email_normalizer_rejects_anything_outside_prefix(): void
    {
        $this->assertNull(SendProposalEmail::toStoragePath('../../.env'));
        $this->assertNull(SendProposalEmail::toStoragePath('.env'));
        $this->assertNull(SendProposalEmail::toStoragePath('crm/proposal-attachments/../secret.pdf'));
        $this->assertNull(SendProposalEmail::toStoragePath('crm/other-dir/file.pdf'));
        $this->assertSame(
            'crm/proposal-attachments/abc123.pdf',
            SendProposalEmail::toStoragePath('/storage/crm/proposal-attachments/abc123.pdf')
        );
        $this->assertSame(
            'crm/proposal-attachments/abc123.pdf',
            SendProposalEmail::toStoragePath('crm/proposal-attachments/abc123.pdf')
        );
    }

    public function test_download_requires_company_owned_reference(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $company = $this->makeCompany();
        $other = Company::create(['name' => 'Other', 'is_active' => true]);
        $user = $this->makeUser($company, []);

        $path = ProposalAttachment::PREFIX.'offer.pdf';
        Storage::disk('local')->put($path, 'pdf-bytes');

        // Not referenced by anything in this company → 404 even though the
        // file exists on disk.
        $this->asCompany($user, $company)
            ->get('crm/api/proposal-attachments/download?path='.urlencode($path))
            ->assertNotFound();

        // Referenced by ANOTHER company's proposal → still 404.
        // saveQuietly bypasses the tenant-drift normalizer so the row
        // stays foreign — a create() would be re-pinned to this company.
        $foreignContact = new CrmContact([
            'company_id' => $other->id,
            'type' => 'lead',
            'contact_status' => 'active',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
        ]);
        $foreignContact->saveQuietly();
        $foreignProposal = new CrmProposal([
            'company_id' => $other->id,
            'contact_id' => $foreignContact->id,
            'subject' => 'Other offer',
            'body' => '<p>x</p>',
            'status' => 'sent',
            'attachments' => [$path],
            'created_by' => $user->id,
        ]);
        $foreignProposal->saveQuietly();
        $this->asCompany($user, $company)
            ->get('crm/api/proposal-attachments/download?path='.urlencode($path))
            ->assertNotFound();

        // Referenced by this company's proposal → download.
        $contact = $this->makeContact($company);
        CrmProposal::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'subject' => 'Our offer',
            'body' => '<p>x</p>',
            'status' => 'sent',
            'attachments' => [$path],
            'created_by' => $user->id,
        ]);
        $this->asCompany($user, $company)
            ->get('crm/api/proposal-attachments/download?path='.urlencode($path))
            ->assertOk();
    }

    /**
     * proposals/store now runs BranchGuard like createAndSend — a
     * restricted user with no pinned session branch must not be able to
     * create a company-level (everyone-visible) proposal.
     */
    public function test_restricted_user_cannot_create_proposal_without_session_branch(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $foreign = $this->makeBranch($company, 'Foreign');
        $user = $this->makeUser($company, [$own, $foreign]);
        $contact = $this->makeContact($company, ['branch_id' => $own->id]);

        $res = $this->asCompany($user, $company)->postJson('crm/api/proposals', [
            'contact_id' => $contact->id,
            'subject' => 'Offer',
            'body' => '<p>Hi</p>',
        ]);
        $res->assertUnprocessable();
        $this->assertTrue($res->json('branch_required') === true);
    }

    public function test_template_attachments_reject_arbitrary_strings(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeUser($company, []);

        $this->asCompany($user, $company)->postJson('crm/api/proposal-templates', [
            'subject' => 'T',
            'body' => 'B',
            'attachments' => ['../../.env'],
        ])->assertUnprocessable();
    }

    // ---------------- portal credential management boundary ----------------

    /**
     * crm_contact_logins has no company_id — tenancy is enforced through
     * the owning contact. A branch-restricted portal admin must not be
     * able to create or manage credentials for contacts outside their
     * assigned branches (C10).
     */
    public function test_restricted_user_cannot_manage_foreign_branch_portal_logins(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $foreign = $this->makeBranch($company, 'Foreign');
        $user = $this->makeUser($company, [$own]);

        $foreignContact = $this->makeContact($company, ['branch_id' => $foreign->id]);

        // Create for a foreign-branch contact → rejected.
        $this->asCompany($user, $company)->postJson('crm/api/contact-logins', [
            'contact_id' => $foreignContact->id,
            'username' => 'foreign-cust',
            'password' => 'S3cr!t12',
        ])->assertUnprocessable();
        $this->assertDatabaseMissing('crm_contact_logins', ['contact_id' => $foreignContact->id]);

        // Existing login on that contact → update/delete both 404.
        $login = \Modules\Crm\Models\CrmContactLogin::create([
            'contact_id' => $foreignContact->id,
            'username' => 'foreign-cust',
            'password' => 'S3cr!t12',
            'is_active' => true,
        ]);
        $this->asCompany($user, $company)->putJson("crm/api/contact-logins/{$login->id}", [
            'is_active' => false,
        ])->assertNotFound();
        $this->asCompany($user, $company)->deleteJson("crm/api/contact-logins/{$login->id}")
            ->assertNotFound();

        // Own-branch contact works normally.
        $ownContact = $this->makeContact($company, ['branch_id' => $own->id]);
        $this->asCompany($user, $company, $own->id)->postJson('crm/api/contact-logins', [
            'contact_id' => $ownContact->id,
            'username' => 'own-cust',
        ])->assertCreated();
    }

    // ---------------- proposal attachment tenancy (C4) ----------------

    /**
     * The attachments prefix is shared across tenants. A caller-supplied
     * path must sit under THIS company's upload subdir or be referenced
     * by a company-owned proposal/template — anything else is a 422, so
     * a foreign tenant's file can never be attached to our outbound mail.
     */
    public function test_proposal_send_rejects_foreign_company_attachment_paths(): void
    {
        Storage::fake('local');
        $company = $this->makeCompany();
        $other = Company::create(['name' => 'Other', 'is_active' => true]);
        $user = $this->makeUser($company, []);
        $contact = $this->makeContact($company);

        // A valid file stored under the OTHER company's upload prefix.
        $foreignPath = ProposalAttachment::companyPrefix($other->id) . 'their-file.pdf';
        Storage::disk('local')->put($foreignPath, 'pdf-bytes');

        $this->asCompany($user, $company)->postJson('crm/api/proposals/send', [
            'contact_id' => $contact->id,
            'subject' => 'Offer',
            'body' => '<p>Hi</p>',
            'attachments' => [$foreignPath],
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('crm_proposals', ['contact_id' => $contact->id]);
    }

    // ---------------- duplicate-match PII preview (R1) ----------------

    public function test_duplicate_warning_masks_foreign_branch_pii(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $foreign = $this->makeBranch($company, 'Foreign');
        $user = $this->makeUser($company, [$own]);

        // Same email exists at a branch the user can't access.
        $this->makeContact($company, [
            'branch_id' => $foreign->id,
            'email' => 'dup@example.com',
            'mobile' => '0712345678',
        ]);
        // And at the user's own branch.
        $this->makeContact($company, [
            'branch_id' => $own->id,
            'email' => 'own@example.com',
            'mobile' => '0799999999',
        ]);

        $res = $this->asCompany($user, $company, $own->id)->postJson('crm/api/contacts', [
            'type' => 'lead',
            'first_name' => 'New',
            'email' => 'dup@example.com',
        ]);
        $res->assertCreated();

        $dup = collect($res->json('duplicates'))->first();
        $this->assertNotNull($dup, 'duplicate warning should still fire');
        $this->assertNull($dup['email'], 'foreign-branch contact email must not leak');
        $this->assertNull($dup['mobile']);
        $this->assertNull($dup['name']);

        // Own-branch duplicates stay fully visible.
        $res2 = $this->asCompany($user, $company, $own->id)->postJson('crm/api/contacts', [
            'type' => 'lead',
            'first_name' => 'New2',
            'email' => 'own@example.com',
        ]);
        $this->assertSame('own@example.com', collect($res2->json('duplicates'))->first()['email']);
    }

    // ---------------- template render branch slice (R2) ----------------

    public function test_template_render_rejects_foreign_branch_contact(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $foreign = $this->makeBranch($company, 'Foreign');
        $user = $this->makeUser($company, [$own]);

        $template = \Modules\Crm\Models\CrmProposalTemplate::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'subject' => 'Hello {contact_name}',
            'body' => 'Dear {contact_name}, your email is {contact_email}',
        ]);
        $foreignContact = $this->makeContact($company, ['branch_id' => $foreign->id]);
        $ownContact = $this->makeContact($company, ['branch_id' => $own->id]);

        $this->asCompany($user, $company)->postJson('crm/api/proposal-templates/render', [
            'template_id' => $template->id,
            'contact_id' => $foreignContact->id,
        ])->assertNotFound();

        $res = $this->asCompany($user, $company)->postJson('crm/api/proposal-templates/render', [
            'template_id' => $template->id,
            'contact_id' => $ownContact->id,
        ]);
        $res->assertOk();
        $this->assertStringContainsString('Jane', $res->json('data.body'));
    }

    // ---------------- proposal honors submitted branch (R3) ----------------

    public function test_proposal_store_stamps_submitted_branch_not_session(): void
    {
        $company = $this->makeCompany();
        $own = $this->makeBranch($company, 'Own');
        $other = $this->makeBranch($company, 'Other');
        // Restricted to both, session UNPINNED (union view) — submitting
        // branch_id=Other must land on Other, not the session's NULL.
        $user = $this->makeUser($company, [$own, $other]);
        $contact = $this->makeContact($company, ['branch_id' => $other->id]);

        $res = $this->asCompany($user, $company)->postJson('crm/api/proposals', [
            'contact_id' => $contact->id,
            'subject' => 'Offer',
            'body' => '<p>Hi</p>',
            'branch_id' => $other->id,
        ]);
        $res->assertCreated();
        $this->assertDatabaseHas('crm_proposals', [
            'id' => $res->json('data.id'),
            'branch_id' => $other->id,
        ]);

        // Foreign branch → 403, nothing written.
        $blocked = $this->makeBranch($company, 'Blocked');
        $blockedContact = $this->makeContact($company, ['branch_id' => $blocked->id]);
        $this->asCompany($user, $company)->postJson('crm/api/proposals', [
            'contact_id' => $blockedContact->id,
            'subject' => 'Offer',
            'body' => '<p>Hi</p>',
            'branch_id' => $blocked->id,
        ])->assertForbidden();
        $this->assertDatabaseMissing('crm_proposals', ['contact_id' => $blockedContact->id]);
    }

    // ---------------- follow-up ownership on writes (R4) ----------------

    private function makeStaff(Company $company, array $codes, array $branches = []): User
    {
        $code = 'crm_'.substr(uniqid(), -6);
        $role = \App\Models\Role::create(['name' => 'CRM '.$code, 'code' => $code, 'status' => 'active']);
        foreach ($codes as $perm) {
            $role->permissions()->attach(
                \App\Models\Permission::firstOrCreate(['code' => $perm], ['name' => $perm, 'status' => 'active'])
            );
        }
        $user = User::factory()->create(['role' => $code]);
        $user->companies()->attach($company);
        if ($branches) {
            $user->branches()->attach(collect($branches)->pluck('id'));
        }

        return $user;
    }

    public function test_followup_writes_require_ownership_or_view_all(): void
    {
        $company = $this->makeCompany();
        $colleague = $this->makeUser($company, []);
        $staff = $this->makeStaff($company, ['crm.view', 'crm.followups.manage']);
        $contact = $this->makeContact($company);

        $foreignOwned = CrmFollowup::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'title' => 'Colleague task',
            'start_datetime' => now(),
            'status' => 'scheduled',
            'type' => 'lead_followup',
            'assigned_to' => $colleague->id,
            'created_by' => $colleague->id,
        ]);

        // Not theirs — status flip and delete both refuse (404 like contacts).
        $this->asCompany($staff, $company)->putJson("crm/api/followups/{$foreignOwned->id}/status", [
            'status' => 'completed',
        ])->assertNotFound();
        $this->asCompany($staff, $company)->deleteJson("crm/api/followups/{$foreignOwned->id}")
            ->assertNotFound();
        $this->assertDatabaseHas('crm_followups', ['id' => $foreignOwned->id, 'status' => 'scheduled']);

        // Their own follow-up works.
        $mine = CrmFollowup::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'title' => 'My task',
            'start_datetime' => now(),
            'status' => 'scheduled',
            'type' => 'lead_followup',
            'assigned_to' => $staff->id,
            'created_by' => $colleague->id,
        ]);
        $this->asCompany($staff, $company)->putJson("crm/api/followups/{$mine->id}/status", [
            'status' => 'completed',
        ])->assertOk();
    }

    // ---------------- company-wide campaign lever (R5) ----------------

    public function test_restricted_user_cannot_write_campaigns(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Only');
        $restricted = $this->makeUser($company, [$branch]);
        $unrestricted = $this->makeUser($company, []);

        $payload = [
            'name' => 'Blast',
            'campaign_type' => 'email',
            'target_type' => 'all_leads',
            'subject' => 'Blast subject',
            'message_body' => 'Hi all',
        ];

        $this->asCompany($restricted, $company, $branch->id)
            ->postJson('crm/api/campaigns', $payload)
            ->assertForbidden();
        $this->assertDatabaseMissing('crm_campaigns', ['name' => 'Blast']);

        $res = $this->asCompany($unrestricted, $company)
            ->postJson('crm/api/campaigns', $payload);
        $res->assertCreated();
        $id = $res->json('data.id');

        // Existing campaign mutations are gated too.
        $this->asCompany($restricted, $company, $branch->id)
            ->postJson("crm/api/campaigns/{$id}/launch")->assertForbidden();
        $this->asCompany($restricted, $company, $branch->id)
            ->deleteJson("crm/api/campaigns/{$id}")->assertForbidden();
    }

    // ---------------- audit branch attribution (R6) ----------------

    public function test_company_level_config_audit_stamps_null_branch(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Desk');
        $user = $this->makeUser($company, []);

        // Session pinned to a branch — the config subject is company-level,
        // so the audit must record NULL, not the actor's working branch.
        $this->asCompany($user, $company, $branch->id)->postJson('crm/api/sources', [
            'name' => 'Radio',
        ])->assertCreated();

        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $company->id,
            'module' => 'crm_metadata',
            'action' => 'created',
            'branch_id' => null,
        ]);
    }

    public function test_contact_audit_preserves_null_branch_subject(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Desk');
        $user = $this->makeUser($company, []);

        // Explicit company-level contact while session sits on a branch —
        // the audit must follow the subject (NULL), not the session.
        $res = $this->asCompany($user, $company, $branch->id)->postJson('crm/api/contacts', [
            'type' => 'lead',
            'first_name' => 'HQ',
            'branch_id' => null,
        ]);
        $res->assertCreated();
        $this->assertNull($res->json('data.branch_id'));

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'crm_contact',
            'action' => 'created',
            'subject_id' => $res->json('data.id'),
            'branch_id' => null,
        ]);
    }

    public function test_proposal_send_accepts_own_company_and_referenced_attachments(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        Storage::fake('local');
        $company = $this->makeCompany();
        $user = $this->makeUser($company, []);
        $contact = $this->makeContact($company);

        // 1) A file under this company's own upload prefix is attachable.
        $ownPath = ProposalAttachment::companyPrefix($company->id) . 'ours.pdf';
        Storage::disk('local')->put($ownPath, 'pdf-bytes');

        $res = $this->asCompany($user, $company)->postJson('crm/api/proposals/send', [
            'contact_id' => $contact->id,
            'subject' => 'Offer',
            'body' => '<p>Hi</p>',
            'attachments' => [$ownPath],
        ]);
        $res->assertCreated();

        // 2) A legacy flat-prefix path already referenced by one of this
        //    company's proposals stays attachable (template attachments).
        $legacyPath = ProposalAttachment::PREFIX . 'shared-terms.pdf';
        CrmProposal::withoutGlobalScopes()->first()->update(['attachments' => [$legacyPath]]);
        Storage::disk('local')->put($legacyPath, 'pdf-bytes');

        $proposal = CrmProposal::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'subject' => 'Second offer',
            'body' => '<p>x</p>',
            'status' => 'draft',
            'created_by' => $user->id,
        ]);

        $this->asCompany($user, $company)->postJson("crm/api/proposals/{$proposal->id}/send", [
            'attachments' => [$legacyPath],
        ])->assertOk();
    }
}
