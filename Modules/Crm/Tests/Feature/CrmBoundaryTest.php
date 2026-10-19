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
        $foreignContact = $this->makeContact($other);
        CrmProposal::withoutGlobalScopes()->create([
            'company_id' => $other->id,
            'contact_id' => $foreignContact->id,
            'subject' => 'Other offer',
            'body' => '<p>x</p>',
            'status' => 'sent',
            'attachments' => [$path],
            'created_by' => $user->id,
        ]);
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
            'password' => 'secret-pass-1',
        ])->assertUnprocessable();
        $this->assertDatabaseMissing('crm_contact_logins', ['contact_id' => $foreignContact->id]);

        // Existing login on that contact → update/delete both 404.
        $login = \Modules\Crm\Models\CrmContactLogin::create([
            'contact_id' => $foreignContact->id,
            'username' => 'foreign-cust',
            'password' => 'secret-pass-1',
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
}
