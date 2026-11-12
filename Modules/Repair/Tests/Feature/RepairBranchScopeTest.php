<?php

namespace Modules\Repair\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\Account;
use Modules\Repair\Database\Seeders\RepairSeeder;
use Modules\Repair\Models\RepBrand;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Models\RepStatus;
use Tests\TestCase;

/**
 * Repair module branch/company hardening (RP-series):
 *  - job-sheet writes resolve through writableBranchId — restricted users
 *    can never mint an invisible NULL-branch ticket, submitted branches
 *    are access-checked, and `0` means company-level (unrestricted only)
 *  - in-use guards on shared masters are scope-free (a session pin must
 *    not hide foreign-branch usage)
 *  - payment accounts must match the money's branch or be company-level
 *  - company-wide config writes are unrestricted-only
 *  - audit branch attribution is NULL-honest
 */
class RepairBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Repair Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        RepairSeeder::seedForCompany($company->id);

        return $company;
    }

    private function makeBranch(Company $company, string $name): Branch
    {
        return Branch::create(['company_id' => $company->id, 'name' => $name, 'is_active' => true]);
    }

    /** admin clears repair.permission; branch rows = restricted slice. */
    private function makeUser(Company $company, array $branches = []): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        if ($branches) {
            $user->branches()->attach(collect($branches)->pluck('id'));
        }

        return $user;
    }

    private function makeCustomer(Company $company, ?int $branchId = null): Customer
    {
        return Customer::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'name' => 'Cust '.uniqid(),
            'code' => 'CUST-'.uniqid(),
            'type' => 'individual',
            'is_active' => true,
        ]);
    }

    private function defaultStatusId(Company $company): ?int
    {
        return RepStatus::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_default', true)->value('id')
            ?? RepStatus::withoutGlobalScopes()->where('company_id', $company->id)->value('id');
    }

    private function makeJobSheet(Company $company, array $overrides = []): RepJobSheet
    {
        return RepJobSheet::withoutGlobalScopes()->create(array_merge([
            'company_id' => $company->id,
            'job_sheet_no' => 'REP-T-'.uniqid(),
            'customer_id' => $this->makeCustomer($company)->id,
            'status_id' => $this->defaultStatusId($company),
        ], $overrides));
    }

    private function asCompany(User $user, Company $company, ?int $sessionBranch = null): self
    {
        $session = ['current_company_id' => $company->id];
        if ($sessionBranch) {
            $session['current_branch_id'] = $sessionBranch;
        }

        return $this->actingAs($user)->withSession($session);
    }

    // ---------------- RP1: job-sheet branch resolution ----------------

    public function test_restricted_unpinned_user_cannot_create_job_sheet(): void
    {
        $company = $this->makeCompany();
        $a = $this->makeBranch($company, 'A');
        $b = $this->makeBranch($company, 'B');
        $user = $this->makeUser($company, [$a, $b]);
        $customer = $this->makeCustomer($company, $a->id);

        $res = $this->asCompany($user, $company)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
        ]);
        $res->assertUnprocessable();
        $this->assertTrue($res->json('branch_required') === true);
        $this->assertDatabaseMissing('rep_job_sheets', ['company_id' => $company->id]);
    }

    public function test_job_sheet_honors_submitted_branch_and_rejects_foreign(): void
    {
        $company = $this->makeCompany();
        $a = $this->makeBranch($company, 'A');
        $b = $this->makeBranch($company, 'B');
        $foreign = $this->makeBranch($company, 'Foreign');
        $user = $this->makeUser($company, [$a, $b]);
        $customer = $this->makeCustomer($company);

        // Session pinned to A, filing at B — the submitted branch wins.
        $res = $this->asCompany($user, $company, $a->id)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'branch_id' => $b->id,
        ]);
        $res->assertCreated();
        $this->assertDatabaseHas('rep_job_sheets', [
            'id' => $res->json('data.id'),
            'branch_id' => $b->id,
        ]);

        // A branch outside the slice → 403, nothing written.
        $this->asCompany($user, $company, $a->id)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'branch_id' => $foreign->id,
        ])->assertForbidden();

        // Company-level (0) is unrestricted-only.
        $this->asCompany($user, $company, $a->id)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'branch_id' => 0,
        ])->assertForbidden();

        $unrestricted = $this->makeUser($company, []);
        $res2 = $this->asCompany($unrestricted, $company, $a->id)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'branch_id' => 0,
        ]);
        $res2->assertCreated();
        $this->assertNull($res2->json('data.branch_id'));
    }

    // ---------------- RP2: scope-free in-use guards ----------------

    public function test_pinned_session_cannot_deactivate_shared_brand_used_at_other_branch(): void
    {
        $company = $this->makeCompany();
        $a = $this->makeBranch($company, 'A');
        $b = $this->makeBranch($company, 'B');
        $user = $this->makeUser($company, []); // unrestricted, session pinned to A
        $brand = RepBrand::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Acme', 'is_active' => true]);

        // The brand is in use at branch B — invisible to a pinned-to-A scope.
        $this->makeJobSheet($company, ['brand_id' => $brand->id, 'branch_id' => $b->id]);

        $this->asCompany($user, $company, $a->id)->putJson("repair/api/brands/{$brand->id}", [
            'name' => 'Acme',
            'is_active' => false,
        ])->assertUnprocessable();

        $this->assertDatabaseHas('rep_brands', ['id' => $brand->id, 'is_active' => true]);
    }

    public function test_pinned_session_cannot_delete_shared_status_used_at_other_branch(): void
    {
        $company = $this->makeCompany();
        $a = $this->makeBranch($company, 'A');
        $b = $this->makeBranch($company, 'B');
        $user = $this->makeUser($company, []);
        $status = RepStatus::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'name' => 'Bench', 'sort_order' => 99, 'is_active' => true,
        ]);
        $this->makeJobSheet($company, ['status_id' => $status->id, 'branch_id' => $b->id]);

        $this->asCompany($user, $company, $a->id)
            ->deleteJson("repair/api/statuses/{$status->id}")
            ->assertUnprocessable();
        $this->assertDatabaseHas('rep_statuses', ['id' => $status->id]);
    }

    // ---------------- RP3: payment-account branch match ----------------

    public function test_deposit_rejects_payment_account_at_another_branch(): void
    {
        $company = $this->makeCompany();
        $a = $this->makeBranch($company, 'A');
        $b = $this->makeBranch($company, 'B');
        $user = $this->makeUser($company, []);
        $job = $this->makeJobSheet($company, ['branch_id' => $a->id]);

        $foreignAccount = Account::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $b->id,
            'account_number' => 'P'.random_int(10000, 99999),
            'name' => 'B Till',
            'account_type' => 'asset',
            'account_sub_type' => 'cash',
            'is_payment_account' => true,
            'is_active' => true,
        ]);

        $this->asCompany($user, $company, $a->id)
            ->postJson("repair/api/job-sheets/{$job->id}/deposits", [
                'amount' => 50,
                'payment_method' => 'BANK_TRANSFER',
                'payment_account_id' => $foreignAccount->id,
            ])->assertUnprocessable();

        $this->assertDatabaseMissing('rep_deposits', ['job_sheet_id' => $job->id]);
    }

    // ---------------- RP5: company-wide levers ----------------

    public function test_restricted_user_cannot_mutate_shared_config(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Only');
        $restricted = $this->makeUser($company, [$branch]);

        $this->asCompany($restricted, $company, $branch->id)
            ->postJson('repair/api/statuses', ['name' => 'Sneaky'])->assertForbidden();
        $this->asCompany($restricted, $company, $branch->id)
            ->postJson('repair/api/brands', ['name' => 'SneakyBrand'])->assertForbidden();
        $this->asCompany($restricted, $company, $branch->id)
            ->postJson('repair/api/imei-flags', [
                'serial_imei' => '99887766',
                'reason' => 'stolen unit',
            ])->assertForbidden();
        $this->asCompany($restricted, $company, $branch->id)
            ->putJson('repair/api/settings', ['default_warranty_days' => 0])
            ->assertForbidden();
    }

    // ---------------- RP4: audit branch attribution ----------------

    public function test_company_level_job_audit_stamps_null_not_session(): void
    {
        $company = $this->makeCompany();
        $a = $this->makeBranch($company, 'A');
        $user = $this->makeUser($company, []);
        $customer = $this->makeCustomer($company);

        // Pinned session, company-level job — the audit follows the subject.
        $res = $this->asCompany($user, $company, $a->id)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'branch_id' => 0,
        ]);
        $res->assertCreated();

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'repair',
            'action' => 'job_created',
            'subject_id' => $res->json('data.id'),
            'branch_id' => null,
        ]);
    }
}
