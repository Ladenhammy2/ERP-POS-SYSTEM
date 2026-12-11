<?php

namespace Modules\Accounting\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\LedgerService;
use App\Models\Company;
use App\Models\User;
use Tests\TestCase;

/**
 * Phase-8 audit proofs — these tests encode the DESIRED behaviour and FAIL
 * on the current code, each one demonstrating a finding in
 * docs/audit/accounting/02-findings-register.md.
 *
 *   ACC-001  REGRESSION GUARD (fixed 2026-12-19): journal_no unique is now
 *            composite (company_id, journal_no); both companies may share a
 *            number. This test PASSES and should keep passing.
 *   ACC-002  no unique index on (company_id, source_type, source_id) → the DB
 *            permits duplicate posted journals for one source document.
 *   ACC-003  repost() hard-deletes a POSTED journal instead of voiding it.
 *   ACC-004  an unmapped account_key silently posts to suspense instead of
 *            failing loudly into acc_posting_failures.
 *   ACC-006  a branch-restricted user can read company-level (NULL-branch)
 *            journals through the global scope.
 *
 * AUDIT-ONLY — do not merge until the findings are fixed.
 */
class AuditFindingsTest extends TestCase
{
    use RefreshDatabase;

    private function company(string $name): Company
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create(['name' => $name, 'is_active' => true, 'default_currency_code' => 'USD']);
        $user->companies()->attach($company);
        AccountingSeeder::seedForCompany($company->id);
        return $company;
    }

    private function twoAccounts(Company $company): array
    {
        $accounts = Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('branch_id')
            ->limit(2)->get();
        return [$accounts[0]->id, $accounts[1]->id];
    }

    private function entry(Company $company, array $overrides = []): array
    {
        [$a, $b] = $this->twoAccounts($company);
        return array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'entry_date' => now()->toDateString(),
            'lines' => [
                ['account_id' => $a, 'debit' => 100],
                ['account_id' => $b, 'credit' => 100],
            ],
        ], $overrides);
    }

    /** @test ACC-001 regression guard — composite (company_id, journal_no) unique
     *  means two companies may legally share JRN-YYYY-00001. Migration
     *  2026_12_19_010100_company_scoped_document_uniques fixed the old global
     *  unique; this test keeps it fixed. PASSES today. */
    public function second_company_can_post_journals(): void
    {
        $co1 = $this->company('Alpha');
        $co2 = $this->company('Beta');
        $ledger = app(LedgerService::class);

        $j1 = $ledger->post($this->entry($co1, ['source_type' => 'manual', 'source_id' => 1]));
        $j2 = $ledger->post($this->entry($co2, ['source_type' => 'manual', 'source_id' => 1]));

        // Same number in two companies is legal under the composite unique —
        // the journals must simply be different rows.
        $this->assertNotSame($j1->id, $j2->id);
        $this->assertSame($co1->id, $j1->company_id);
        $this->assertSame($co2->id, $j2->company_id);
    }

    /** @test ACC-002 — the database must refuse a second POSTED journal for one source. */
    public function duplicate_posted_journal_for_same_source_is_rejected_by_db(): void
    {
        $co = $this->company('Alpha');
        $ledger = app(LedgerService::class);

        $ledger->post($this->entry($co, ['source_type' => 'pos_sale', 'source_id' => 999]));

        // Simulates the losing side of a double-submit race: a second insert
        // for the same (company, source_type, source_id) while status=posted.
        $threw = false;
        try {
            Journal::withoutGlobalScopes()->create([
                'company_id' => $co->id, 'branch_id' => null,
                'journal_no' => 'JRN-TEST-DUP', 'entry_date' => now()->toDateString(),
                'source_type' => 'pos_sale', 'source_id' => 999,
                'status' => 'posted', 'posted_at' => now(),
            ]);
        } catch (\Throwable) {
            $threw = true;
        }

        $this->assertTrue($threw,
            'A unique constraint on (company_id, source_type, source_id) for posted journals should exist.');
    }

    /** @test ACC-003 — reposting an edited document must VOID the old journal, not delete it. */
    public function repost_voids_the_superseded_journal_instead_of_deleting(): void
    {
        $co = $this->company('Alpha');
        $ledger = app(LedgerService::class);

        $first = $ledger->post($this->entry($co, ['source_type' => 'pos_sale', 'source_id' => 5]));
        $firstNo = $first->journal_no;

        $ledger->repost($this->entry($co, ['source_type' => 'pos_sale', 'source_id' => 5]));

        $old = Journal::withoutGlobalScopes()->where('journal_no', $firstNo)->first();
        $this->assertNotNull($old, 'The superseded journal must remain on the books (as voided), not be deleted.');
        $this->assertSame('voided', $old->status);
    }

    /** @test ACC-004 — an unmapped account_key must fail loudly, not land in suspense. */
    public function unmapped_account_key_fails_instead_of_posting_to_suspense(): void
    {
        $co = $this->company('Alpha');
        $ledger = app(LedgerService::class);
        [$a] = $this->twoAccounts($co);

        $threw = false;
        try {
            $ledger->post($this->entry($co, [
                'source_type' => 'manual', 'source_id' => 7,
                'lines' => [
                    ['account_id' => $a, 'debit' => 50],
                    ['account_key' => 'key.that.does.not.exist', 'credit' => 50],
                ],
            ]));
        } catch (\Modules\Accounting\Exceptions\UnmappedAccountException) {
            $threw = true;
        }

        $this->assertTrue($threw,
            'An unmapped key should throw UnmappedAccountException so acc_posting_failures flags the gap — not silently post to suspense.');
    }

    /** @test ACC-006 — a branch-only user must not see NULL-branch journals in the register. */
    public function restricted_user_cannot_read_company_level_journals(): void
    {
        $co = $this->company('Alpha');
        $ledger = app(LedgerService::class);
        $ledger->post($this->entry($co, ['branch_id' => null, 'source_type' => 'manual', 'source_id' => 9]));

        // Branch-restricted user with exactly one branch.
        $user = User::factory()->create(['role' => 'cashier']);
        $user->companies()->attach($co);
        $branch = \App\Models\Branch::create([
            'company_id' => $co->id, 'name' => 'B1', 'is_active' => true,
        ]);
        $user->branches()->attach($branch->id);

        Session::put('current_company_id', $co->id);
        Session::forget('current_branch_id');
        \Auth::login($user);

        $visible = Journal::query()->pluck('id');
        $this->assertCount(0, $visible,
            'Branch-restricted users should not see company-level (NULL-branch) journals — report queries already exclude them.');
    }
}
