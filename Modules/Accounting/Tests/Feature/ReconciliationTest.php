<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\JournalLine;
use Modules\Accounting\Models\ReconMatch;
use Modules\Accounting\Models\ReconStatement;
use Modules\Accounting\Models\ReconLine;
use Modules\Accounting\Services\LedgerService;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Statement reconciliation (v2): import external lines, resolve each —
 * matched to a SET of posted journal lines (one bank movement ↔ many
 * ledger payments) or booked through a write-off draft journal — then
 * confirm only when the arithmetic ties AND every line is resolved.
 * A journal line is claimed once globally, DB-enforced.
 */
class ReconciliationTest extends TestCase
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
        AccountingSeeder::seedForCompany($company->id);

        return [$user, $company];
    }

    private function leafAccount(Company $company, string $number): Account
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('account_number', $number)
            ->firstOrFail();
    }

    /** Post a balanced journal: Dr cash / Cr revenue for $amount. */
    private function postJournal(Company $company, float $amount, array $extra = []): Journal
    {
        $cash = $this->leafAccount($company, '1010');
        $revenue = $this->leafAccount($company, '4100');

        return app(LedgerService::class)->post([
            'company_id' => $company->id,
            'entry_date' => now()->toDateString(),
            'memo' => 'Test entry',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => $amount],
                ['account_id' => $revenue->id, 'credit' => $amount],
            ],
        ] + $extra);
    }

    private function makeStatement(User $user, Account $account): ReconStatement
    {
        $res = $this->actingAs($user)->postJson('accounting/api/reconciliations', [
            'account_id' => $account->id,
            'period_start' => now()->subDays(7)->toDateString(),
            'period_end' => now()->addDays(2)->toDateString(),
            'opening_balance' => 0,
            'source' => 'bank',
        ]);

        $res->assertCreated();

        return ReconStatement::withoutGlobalScopes()->findOrFail($res->json('data.id'));
    }

    private function cashJournalLine(Journal $journal, Account $account): JournalLine
    {
        return $journal->lines->firstWhere('account_id', $account->id);
    }

    // ── Lifecycle ───────────────────────────────────────────────────

    public function test_full_lifecycle_import_match_writeoff_confirm(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        // Import: +100 deposit, -30 fee, a bad row, and an exact duplicate
        // of the deposit row — dedupe must skip it.
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'csv' => implode("\n", [
                now()->toDateString() . ",POS deposit,100.00,DEP-1",
                now()->toDateString() . ",Bank fee,-30.00",
                "not-a-date,broken,5.00",
                now()->toDateString() . ",POS deposit,100.00,DEP-1",
            ]),
        ])->assertCreated()->assertJson(['imported' => 2]);

        $this->assertSame(2, $statement->lines()->count());

        // The +100 line auto-matches the posted journal's cash debit.
        $journal = $this->postJournal($company, 100);
        $journalLine = $this->cashJournalLine($journal, $account);

        $this->actingAs($user)
            ->postJson("accounting/api/reconciliations/{$statement->id}/auto-match")
            ->assertOk()->assertJson(['matched' => 1]);

        $matched = ReconMatch::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($journalLine->id, $matched->journal_line_id);
        $this->assertSame('auto', $matched->match_type);

        // Confirm refuses while the fee line is unresolved.
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/confirm", [
            'closing_balance' => 70,
        ])->assertUnprocessable();

        // Resolve it via the write-off path → draft journal.
        $fee = $statement->lines()->where('amount', -30)->firstOrFail();
        $expense = $this->leafAccount($company, '5200');
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines/{$fee->id}/write-off", [
            'account_id' => $expense->id,
        ])->assertCreated();

        $fee->refresh();
        $this->assertSame('booked', $fee->status);
        $this->assertNotNull($fee->booked_journal_id);
        $booked = Journal::withoutGlobalScopes()->findOrFail($fee->booked_journal_id);
        $this->assertSame('draft', $booked->status);
        $this->assertSame('recon_line', $booked->source_type);
        $this->assertSame($fee->id, $booked->source_id);

        // Now it confirms: opening 0 + lines (100 − 30) = 70.
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/confirm", [
            'closing_balance' => 999,
        ])->assertUnprocessable();

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/confirm", [
            'closing_balance' => 70,
        ])->assertOk();

        $statement->refresh();
        $this->assertSame('confirmed', $statement->status);
        $this->assertSame($user->id, $statement->confirmed_by);

        // Confirmed = immutable.
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/auto-match")
            ->assertUnprocessable();
        $this->actingAs($user)->deleteJson("accounting/api/reconciliations/{$statement->id}")
            ->assertUnprocessable();
    }

    // ── One bank line ← many journal lines (aggregated settlement) ──

    public function test_statement_line_matches_many_journal_lines(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'lines' => [['line_date' => now()->toDateString(), 'description' => 'Day settlement', 'amount' => 150]],
        ])->assertCreated();
        $line = $statement->lines()->firstOrFail();

        // Two sales deposited as one bank movement.
        $j1 = $this->postJournal($company, 100);
        $j2 = $this->postJournal($company, 50);
        $ids = [
            $this->cashJournalLine($j1, $account)->id,
            $this->cashJournalLine($j2, $account)->id,
        ];

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $line->id,
            'journal_line_ids' => $ids,
        ])->assertOk();

        $this->assertSame(2, ReconMatch::withoutGlobalScopes()->where('statement_line_id', $line->id)->count());
        $line->refresh();
        $this->assertSame('matched', $line->status);
        $this->assertTrue($line->fresh()->isResolved());
    }

    // ── One-claim guarantee ─────────────────────────────────────────

    public function test_journal_line_cannot_be_claimed_twice(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'lines' => [
                ['line_date' => now()->toDateString(), 'description' => 'A', 'amount' => 75],
                ['line_date' => now()->toDateString(), 'description' => 'B', 'amount' => 75],
            ],
        ])->assertCreated();

        $journal = $this->postJournal($company, 75);
        $jlId = $this->cashJournalLine($journal, $account)->id;
        [$lineA, $lineB] = $statement->lines()->orderBy('id')->get();

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $lineA->id,
            'journal_line_ids' => [$jlId],
        ])->assertOk();

        // Same journal line to a second statement line → refused, not 500.
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $lineB->id,
            'journal_line_ids' => [$jlId],
        ])->assertUnprocessable();

        $this->assertSame(1, ReconMatch::withoutGlobalScopes()->where('journal_line_id', $jlId)->count());
    }

    // ── Guards ──────────────────────────────────────────────────────

    public function test_match_rejects_draft_journal_and_wrong_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'lines' => [['line_date' => now()->toDateString(), 'description' => 'x', 'amount' => 50]],
        ])->assertCreated();
        $line = $statement->lines()->firstOrFail();

        // Draft journals can't be claimed.
        $draft = app(LedgerService::class)->draft([
            'company_id' => $company->id,
            'entry_date' => now()->toDateString(),
            'lines' => [
                ['account_id' => $account->id, 'debit' => 50],
                ['account_id' => $this->leafAccount($company, '4100')->id, 'credit' => 50],
            ],
        ]);
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $line->id,
            'journal_line_ids' => [$draft->lines->firstWhere('account_id', $account->id)->id],
        ])->assertUnprocessable();

        // Posted but on a different account → refused.
        $journal = $this->postJournal($company, 50);
        $revenueLine = $journal->lines->firstWhere('account_id', $this->leafAccount($company, '4100')->id);
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $line->id,
            'journal_line_ids' => [$revenueLine->id],
        ])->assertUnprocessable();
    }

    public function test_write_off_validates_contra_and_unbook_releases(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'lines' => [['line_date' => now()->toDateString(), 'description' => 'Bank fee', 'amount' => -12]],
        ])->assertCreated();
        $line = $statement->lines()->firstOrFail();

        // Group accounts and the payment account itself are refused.
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines/{$line->id}/write-off", [
            'account_id' => $this->leafAccount($company, '5000')->id,
        ])->assertUnprocessable();
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines/{$line->id}/write-off", [
            'account_id' => $account->id,
        ])->assertUnprocessable();

        // Book it, then unbook — line returns to open, draft is discarded.
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines/{$line->id}/write-off", [
            'account_id' => $this->leafAccount($company, '5200')->id,
        ])->assertCreated();

        $journalId = $line->fresh()->booked_journal_id;
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines/{$line->id}/unbook")
            ->assertOk();

        $line->refresh();
        $this->assertSame('open', $line->status);
        $this->assertNull($line->booked_journal_id);
        $this->assertNull(Journal::withoutGlobalScopes()->find($journalId));
    }

    public function test_voided_writeoff_journal_releases_the_line(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'lines' => [['line_date' => now()->toDateString(), 'description' => 'Fee', 'amount' => -20]],
        ])->assertCreated();
        $line = $statement->lines()->firstOrFail();

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines/{$line->id}/write-off", [
            'account_id' => $this->leafAccount($company, '5200')->id,
        ])->assertCreated();
        $journal = Journal::withoutGlobalScopes()->findOrFail($line->fresh()->booked_journal_id);

        // Approve it (admin bypasses maker-checker), fund the cash account
        // first so the credit clears the sufficiency check.
        $this->postJournal($company, 100);
        $this->actingAs($user)->postJson("accounting/api/journals/{$journal->id}/approve")->assertOk();

        // Void the posted write-off → the statement line reopens.
        $this->actingAs($user)->postJson("accounting/api/journals/{$journal->id}/void", [
            'reason' => 'Booked to the wrong account',
        ])->assertOk();

        $line->refresh();
        $this->assertSame('open', $line->status);
        $this->assertNull($line->booked_journal_id);
    }

    public function test_deleting_line_frees_its_journal_lines(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'lines' => [
                ['line_date' => now()->toDateString(), 'description' => 'A', 'amount' => 40],
                ['line_date' => now()->toDateString(), 'description' => 'B', 'amount' => 40],
            ],
        ])->assertCreated();
        [$lineA, $lineB] = $statement->lines()->orderBy('id')->get();

        $journal = $this->postJournal($company, 40);
        $jlId = $this->cashJournalLine($journal, $account)->id;

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $lineA->id,
            'journal_line_ids' => [$jlId],
        ])->assertOk();

        // Deleting the line releases the claim — B can now take it.
        $this->actingAs($user)->deleteJson("accounting/api/reconciliations/{$statement->id}/lines/{$lineA->id}")
            ->assertOk();
        $this->assertSame(0, ReconMatch::withoutGlobalScopes()->where('journal_line_id', $jlId)->count());

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $lineB->id,
            'journal_line_ids' => [$jlId],
        ])->assertOk();
    }

    // ── Invariants added in the hardening pass ──────────────────────

    public function test_booked_line_and_its_statement_cannot_be_deleted(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'lines' => [['line_date' => now()->toDateString(), 'description' => 'Fee', 'amount' => -15]],
        ])->assertCreated();
        $line = $statement->lines()->firstOrFail();

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines/{$line->id}/write-off", [
            'account_id' => $this->leafAccount($company, '5200')->id,
        ])->assertCreated();

        // Deleting the line or the statement would orphan the draft journal
        // — both must refuse until the booking is released.
        $this->actingAs($user)->deleteJson("accounting/api/reconciliations/{$statement->id}/lines/{$line->id}")
            ->assertUnprocessable();
        $this->actingAs($user)->deleteJson("accounting/api/reconciliations/{$statement->id}")
            ->assertUnprocessable();

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines/{$line->id}/unbook")
            ->assertOk();
        $this->actingAs($user)->deleteJson("accounting/api/reconciliations/{$statement->id}")
            ->assertOk();
    }

    public function test_match_rejects_journal_line_on_the_wrong_side(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'lines' => [['line_date' => now()->toDateString(), 'description' => 'In', 'amount' => 50]],
        ])->assertCreated();
        $line = $statement->lines()->firstOrFail();

        // A journal that CREDITS 1010 — wrong side for an inflow line.
        $journal = app(LedgerService::class)->post([
            'company_id' => $company->id,
            'entry_date' => now()->toDateString(),
            'lines' => [
                ['account_id' => $this->leafAccount($company, '5200')->id, 'debit' => 50],
                ['account_id' => $account->id, 'credit' => 50],
            ],
        ]);
        $creditLine = $journal->lines->firstWhere('account_id', $account->id);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $line->id,
            'journal_line_ids' => [$creditLine->id],
        ])->assertUnprocessable();

        // The journal line stays unclaimed — free to match an outflow later.
        $this->assertSame(0, ReconMatch::withoutGlobalScopes()->where('journal_line_id', $creditLine->id)->count());
    }

    public function test_match_rejects_adding_to_fully_covered_line(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'lines' => [['line_date' => now()->toDateString(), 'description' => 'In', 'amount' => 50]],
        ])->assertCreated();
        $line = $statement->lines()->firstOrFail();

        $j1 = $this->postJournal($company, 50);
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $line->id,
            'journal_line_ids' => [$this->cashJournalLine($j1, $account)->id],
        ])->assertOk();

        // Covered exactly — attaching more would over-cover, so it refuses.
        $j2 = $this->postJournal($company, 25);
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $line->id,
            'journal_line_ids' => [$this->cashJournalLine($j2, $account)->id],
        ])->assertUnprocessable();
    }

    public function test_confirmed_statement_keeps_booked_trail_after_journal_void(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'lines' => [['line_date' => now()->toDateString(), 'description' => 'Fee', 'amount' => -20]],
        ])->assertCreated();
        $line = $statement->lines()->firstOrFail();

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines/{$line->id}/write-off", [
            'account_id' => $this->leafAccount($company, '5200')->id,
        ])->assertCreated();
        $journal = Journal::withoutGlobalScopes()->findOrFail($line->fresh()->booked_journal_id);

        $this->postJournal($company, 100); // fund cash so the credit clears sufficiency
        $this->actingAs($user)->postJson("accounting/api/journals/{$journal->id}/approve")->assertOk();

        // Confirm, THEN void — the booked trail must stay on the locked
        // statement instead of leaving an unresolvable open line.
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/confirm", [
            'closing_balance' => -20,
        ])->assertOk();

        $this->actingAs($user)->postJson("accounting/api/journals/{$journal->id}/void", [
            'reason' => 'Duplicate write-off',
        ])->assertOk();

        $line->refresh();
        $this->assertSame('booked', $line->status);
        $this->assertSame($journal->id, $line->booked_journal_id);
    }

    public function test_statement_rejects_non_payment_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $revenue = $this->leafAccount($company, '4100');

        $this->actingAs($user)->postJson('accounting/api/reconciliations', [
            'account_id' => $revenue->id,
            'period_start' => now()->toDateString(),
            'period_end' => now()->toDateString(),
            'opening_balance' => 0,
            'source' => 'bank',
        ])->assertUnprocessable();
    }

    public function test_statements_are_tenant_scoped(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $statement = $this->makeStatement($user, $this->leafAccount($company, '1010'));

        // A second company the user belongs to still can't see or touch it —
        // the global company scope filters the row out entirely.
        $otherCompany = Company::create(['name' => 'Other', 'is_active' => true]);
        $user->companies()->attach($otherCompany);
        Session::put('current_company_id', $otherCompany->id);

        $this->actingAs($user)->getJson("accounting/api/reconciliations/{$statement->id}")->assertNotFound();
        $this->actingAs($user)->getJson('accounting/api/reconciliations')
            ->assertOk()->assertJsonCount(0, 'data');
    }
}
