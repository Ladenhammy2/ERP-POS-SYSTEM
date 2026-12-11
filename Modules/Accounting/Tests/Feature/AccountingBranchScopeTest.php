<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\JournalLine;
use Modules\Accounting\Models\ReconLine;
use Modules\Accounting\Models\ReconMatch;
use Modules\Accounting\Models\ReconStatement;
use Modules\Accounting\Notifications\AccountingPostingFailedNotification;
use Modules\Accounting\Services\PostingService;
use Tests\TestCase;

/**
 * Branch-scope regressions for the Accounting module — findings A1..A9:
 * journal void on company-level rows, explicit-NULL branch resolution in
 * the ledger, line-account/journal branch mismatches, deposit/withdraw and
 * suspense-write gating, cross-branch leaks in unlinked/suspense and
 * reconciliation lists, and company-wide levers reachable by restricted
 * users.
 */
class AccountingBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        return Company::create([
            'name' => 'Co ' . uniqid(),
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

    /** Branch-restricted member (company_user + branch_user rows). */
    private function restrictedUser(Company $company, array $branches, array $permissionCodes): User
    {
        $role = Role::create(['name' => 'R ' . uniqid(), 'code' => 'r_' . uniqid(), 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::create(['name' => $code, 'code' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => $role->code]);
        $user->companies()->attach($company);
        $user->branches()->attach(collect($branches)->pluck('id'));

        return $user;
    }

    /** Unrestricted member — company_user only. */
    private function companyUser(Company $company): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);

        return $user;
    }

    private function account(Company $company, ?int $branchId, array $attrs = []): Account
    {
        return Account::withoutGlobalScopes()->create(array_merge([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'account_number' => '7' . random_int(1000, 9999) . random_int(10, 99),
            'name' => 'Acc ' . uniqid(),
            'account_type' => 'asset',
            'account_sub_type' => 'cash',
            'is_active' => true,
        ], $attrs));
    }

    private function postedJournal(Company $company, ?int $branchId, Account $debit, Account $credit): Journal
    {
        $journal = Journal::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'journal_no' => 'JRN-TEST-' . uniqid(),
            'entry_date' => now()->toDateString(),
            'status' => 'posted',
            'source_type' => 'manual_journal',
            'posted_at' => now(),
        ]);
        JournalLine::withoutGlobalScopes()->create([
            'journal_id' => $journal->id, 'account_id' => $debit->id, 'debit' => 100, 'credit' => 0,
        ]);
        JournalLine::withoutGlobalScopes()->create([
            'journal_id' => $journal->id, 'account_id' => $credit->id, 'debit' => 0, 'credit' => 100,
        ]);

        return $journal;
    }

    // ── A1 — void must gate branch like approve/discard ──────────────────

    public function test_restricted_user_cannot_void_company_level_journal(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $d = $this->account($company, null);
        $c = $this->account($company, null, ['account_type' => 'liability', 'account_sub_type' => 'accounts_payable']);

        $nullJournal = $this->postedJournal($company, null, $d, $c);
        $aJournal = $this->postedJournal($company, $branchA->id, $d, $c);

        $user = $this->restrictedUser($company, [$branchA], ['journals.view', 'journals.void']);

        // Company-level journal is invisible to a restricted user — the
        // scoped find 404s rather than exposing its existence.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson("accounting/api/journals/{$nullJournal->id}/void", ['reason' => 'Trying to void company journal'])
            ->assertStatus(404);
        $this->assertSame('posted', $nullJournal->fresh()->status);

        // Own-branch journal still voids (reversal lands on branch A).
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson("accounting/api/journals/{$aJournal->id}/void", ['reason' => 'Correcting entry mistake'])
            ->assertOk();
        $this->assertSame('voided', $aJournal->fresh()->status);
    }

    // ── A2 — explicit company-level must not fall back to the session ────

    public function test_explicit_company_level_branch_stamps_null_not_session(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $d = $this->account($company, null);
        $c = $this->account($company, null, ['account_type' => 'liability', 'account_sub_type' => 'accounts_payable']);
        $c->update(['current_balance' => 1000]); // headroom for the credit line

        $user = $this->companyUser($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchB->id])
            ->postJson('accounting/api/journals', [
                'entry_date' => now()->toDateString(),
                'branch_id' => 0, // explicit Head Office
                'lines' => [
                    ['account_id' => $d->id, 'debit' => 100],
                    ['account_id' => $c->id, 'credit' => 100],
                ],
            ])->assertStatus(201);

        $journal = Journal::withoutGlobalScopes()->where('source_type', 'manual_journal')->firstOrFail();
        $this->assertNull($journal->branch_id, 'Explicit branch_id=0 must land company-level, not the session branch');
    }

    // ── A7 — a branch-A journal must not move a branch-B account ─────────

    public function test_journal_lines_must_not_touch_foreign_branch_account(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $branchC = $this->makeBranch($company, 'C');

        $debitAcc = $this->account($company, null);
        $foreignAcc = $this->account($company, $branchB->id, ['account_type' => 'liability', 'account_sub_type' => 'accounts_payable', 'current_balance' => 1000]);

        $user = $this->restrictedUser($company, [$branchA, $branchC], ['journals.view', 'journals.create']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson('accounting/api/journals', [
                'entry_date' => now()->toDateString(),
                'branch_id' => $branchA->id,
                'lines' => [
                    ['account_id' => $debitAcc->id, 'debit' => 100],
                    ['account_id' => $foreignAcc->id, 'credit' => 100],
                ],
            ])->assertStatus(422);

        $this->assertSame(0, Journal::withoutGlobalScopes()->count(), 'The rejected draft must not persist');
    }

    // ── A3 — deposits/withdrawals gate on the payment account's branch ───

    public function test_deposit_follows_payment_account_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $branchC = $this->makeBranch($company, 'C');

        $payA = $this->account($company, $branchA->id, ['is_payment_account' => true]);
        $payB = $this->account($company, $branchB->id, ['is_payment_account' => true]);
        $payNull = $this->account($company, null, ['is_payment_account' => true]);
        $contra = $this->account($company, null, ['account_type' => 'equity', 'account_sub_type' => 'retained_earnings']);

        $payload = fn ($accountId) => [
            'account_id' => $accountId,
            'credit_account_id' => $contra->id,
            'amount' => 50,
            'entry_date' => now()->toDateString(),
        ];

        // Multi-branch restricted user — no auto-pin.
        $user = $this->restrictedUser($company, [$branchA, $branchC], ['accounting.view', 'payments.manage']);

        // Foreign-branch payment account → 403.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('accounting/api/payment-accounts/deposit', $payload($payB->id))
            ->assertStatus(403);

        // Company-level account + no working branch → 422 (NULL draft would
        // be invisible to the maker and any restricted approver).
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('accounting/api/payment-accounts/deposit', $payload($payNull->id))
            ->assertStatus(422);

        // Branch-tagged own account → draft lands on the ACCOUNT's branch.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('accounting/api/payment-accounts/deposit', $payload($payA->id))
            ->assertStatus(201);

        $journal = Journal::withoutGlobalScopes()->where('source_type', 'deposit')->firstOrFail();
        $this->assertSame($branchA->id, $journal->branch_id);
    }

    // ── A4 — linkSuspense gates on the suspense journal's branch ─────────

    public function test_linksuspense_gates_journal_branch_and_stamps_it(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $branchC = $this->makeBranch($company, 'C');

        $suspense = $this->account($company, null, ['account_sub_type' => 'suspense']);
        $other = $this->account($company, null, ['account_type' => 'liability', 'account_sub_type' => 'accounts_payable']);
        $target = $this->account($company, null, ['is_payment_account' => true]);

        $journalB = $this->postedJournal($company, $branchB->id, $suspense, $other);

        $user = $this->restrictedUser($company, [$branchA, $branchC], ['accounting.view', 'payments.manage']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('accounting/api/payment-accounts/link-suspense', [
                'journal_id' => $journalB->id,
                'account_id' => $target->id,
            ])->assertStatus(403);

        // Unrestricted user reclassifying a NULL-branch suspense journal:
        // the correction must stay company-level even when the actor's
        // session is pinned elsewhere (the A2 explicit-null fix).
        $nullJournal = $this->postedJournal($company, null, $suspense, $other);
        $admin = $this->companyUser($company);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchB->id])
            ->postJson('accounting/api/payment-accounts/link-suspense', [
                'journal_id' => $nullJournal->id,
                'account_id' => $target->id,
            ])->assertOk();

        $correction = Journal::withoutGlobalScopes()->where('source_type', 'suspense_correction')->firstOrFail();
        $this->assertNull($correction->branch_id);
    }

    // ── A5 — suspense surfaces are branch-sliced ─────────────────────────

    public function test_unlinked_suspense_rows_are_branch_sliced(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $branchC = $this->makeBranch($company, 'C');

        $suspense = $this->account($company, null, ['account_sub_type' => 'suspense']);
        $other = $this->account($company, null, ['account_type' => 'liability', 'account_sub_type' => 'accounts_payable']);

        $jA = $this->postedJournal($company, $branchA->id, $suspense, $other);
        $jB = $this->postedJournal($company, $branchB->id, $suspense, $other);
        $jNull = $this->postedJournal($company, null, $suspense, $other);

        $user = $this->restrictedUser($company, [$branchA, $branchC], ['accounting.view']);

        $rows = $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('accounting/api/payment-accounts/unlinked')
            ->assertOk()
            ->json('data');

        $suspenseIds = collect($rows)->where('kind', 'suspense')->pluck('journal_id');
        $this->assertContains($jA->id, $suspenseIds);
        $this->assertNotContains($jB->id, $suspenseIds, 'Foreign-branch suspense journal leaked');
        $this->assertNotContains($jNull->id, $suspenseIds, 'Company-level suspense journal leaked');
    }

    // ── A6 — reconciliation statements follow account branch ─────────────

    public function test_recon_statement_inherits_account_branch_and_null_is_gated(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $branchC = $this->makeBranch($company, 'C');

        $payA = $this->account($company, $branchA->id, ['is_payment_account' => true]);
        $payB = $this->account($company, $branchB->id, ['is_payment_account' => true]);
        $payNull = $this->account($company, null, ['is_payment_account' => true]);

        $payload = fn ($accountId, $extra = []) => array_merge([
            'account_id' => $accountId,
            'period_start' => now()->subMonth()->toDateString(),
            'period_end' => now()->toDateString(),
            'opening_balance' => 0,
            'source' => 'bank',
        ], $extra);

        $user = $this->restrictedUser($company, [$branchA, $branchC], ['journals.view', 'journals.create']);

        // Foreign-branch account → 403.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('accounting/api/reconciliations', $payload($payB->id))
            ->assertStatus(403);

        // Company-level account + no working location → 422.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('accounting/api/reconciliations', $payload($payNull->id))
            ->assertStatus(422);

        // Branch account → the statement lands on the account's branch even
        // when no branch_id was submitted.
        $res = $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('accounting/api/reconciliations', $payload($payA->id))
            ->assertStatus(201);
        $statement = ReconStatement::withoutGlobalScopes()->findOrFail($res->json('data.id'));
        $this->assertSame($branchA->id, $statement->branch_id);
    }

    public function test_recon_match_cannot_claim_foreign_branch_journal_line(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');

        $payA = $this->account($company, $branchA->id, ['is_payment_account' => true]);

        // Branch-B journal moving money through the branch-A payment
        // account — its lines live on B.
        $journalB = Journal::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchB->id,
            'journal_no' => 'JRN-B-' . uniqid(),
            'entry_date' => now()->toDateString(),
            'status' => 'posted',
            'posted_at' => now(),
        ]);
        $lineB = JournalLine::withoutGlobalScopes()->create([
            'journal_id' => $journalB->id, 'account_id' => $payA->id, 'debit' => 75, 'credit' => 0,
        ]);

        $statement = ReconStatement::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'account_id' => $payA->id,
            'period_start' => now()->subMonth()->toDateString(),
            'period_end' => now()->toDateString(),
            'opening_balance' => 0,
            'source' => 'bank',
            'status' => 'open',
        ]);
        $reconLine = ReconLine::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'statement_id' => $statement->id,
            'line_date' => now()->toDateString(),
            'amount' => 75,
        ]);

        $user = $this->restrictedUser($company, [$branchA], ['journals.view', 'journals.create']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson("accounting/api/reconciliations/{$statement->id}/match", [
                'recon_line_id' => $reconLine->id,
                'journal_line_ids' => [$lineB->id],
            ])->assertStatus(403);

        $this->assertSame(0, ReconMatch::withoutGlobalScopes()->where('statement_line_id', $reconLine->id)->count());
    }

    // ── A8 — company-wide levers are unrestricted-only ───────────────────

    public function test_company_wide_levers_require_unrestricted_user(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $nullAccount = $this->account($company, null);
        $aAccount = $this->account($company, $branchA->id);

        $user = $this->restrictedUser($company, [$branchA],
            ['accounting.view', 'accounting.manage', 'accounts.manage']);

        // Period close — freezes every branch.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson('accounting/api/accounting-periods/close', ['year' => (int) now()->year, 'month' => (int) now()->month])
            ->assertStatus(403);

        // Company-level account rename — shared master.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->putJson("accounting/api/accounts/{$nullAccount->id}", [
                'account_number' => $nullAccount->account_number,
                'name' => 'Renamed',
                'account_type' => 'asset',
            ])->assertStatus(403);
        $this->assertNotSame('Renamed', $nullAccount->fresh()->name);

        // Own-branch account still editable.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->putJson("accounting/api/accounts/{$aAccount->id}", [
                'account_number' => $aAccount->account_number,
                'name' => 'Branch Till Renamed',
                'account_type' => 'asset',
            ])->assertOk();
    }

    // ── A9 — failure alerts skip branch-restricted recipients ────────────

    public function test_posting_failure_alert_skips_branch_restricted_users(): void
    {
        Notification::fake();

        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');

        // Restricted admin (admin role + branch rows) — must NOT be alerted.
        $restrictedAdmin = User::factory()->create(['role' => 'admin']);
        $restrictedAdmin->companies()->attach($company);
        $restrictedAdmin->branches()->attach($branchA->id);

        $openAdmin = $this->companyUser($company);

        // No suspense account seeded → the unmapped expense key throws inside
        // the posting closure, recordFailure() flags it and notifies.
        $expense = \App\Models\POSbot\Expense::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'expense_number' => 'EXP-' . uniqid(),
            'expense_date' => now()->toDateString(),
            'description' => 'Test expense',
            'amount' => 100,
            'status' => 'APPROVED',
        ]);

        $journal = app(PostingService::class)->postExpenseAccrual($expense);
        $this->assertNull($journal, 'Posting without a suspense account must fail');
        $this->assertDatabaseHas('acc_posting_failures', [
            'company_id' => $company->id,
            'source_type' => 'expense',
            'source_id' => $expense->id,
        ]);

        Notification::assertSentTo($openAdmin, AccountingPostingFailedNotification::class);
        Notification::assertNotSentTo($restrictedAdmin, AccountingPostingFailedNotification::class);
    }
}
