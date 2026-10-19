<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\ReconStatement;
use Modules\Accounting\Models\ReconLine;
use Modules\Accounting\Services\LedgerService;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * A19: current_balance must tie to Σ posted journal lines — drift is
 *     surfaced on the integrity monitor and repairable via --fix.
 * A20: bank/MM statement reconciliation — import lines, match them to
 *     posted journal lines one-to-one, confirm only when the statement
 *     ties; confirmed statements are immutable.
 * A23: FX capture — journals record source-document currency, rate and
 *     foreign total; manual entries accept them; payslip postings in a
 *     foreign currency use the base-currency twin and stamp the rate.
 */
class AccountingHardeningA19A23Test extends TestCase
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

    // ── A19 ─────────────────────────────────────────────────────────────

    public function test_verify_balances_clean_and_detects_drift(): void
    {
        [, $company] = $this->setupCompanyScope();
        $ledger = app(LedgerService::class);

        $this->postJournal($company, 100);
        $this->assertSame([], $ledger->verifyBalances($company->id));

        // Tamper directly — e.g. a manual UPDATE bypassing the posting path.
        $cash = $this->leafAccount($company, '1010');
        $cash->update(['current_balance' => (float) $cash->current_balance + 50]);

        $drift = $ledger->verifyBalances($company->id);
        $this->assertCount(1, $drift);
        $this->assertSame('1010', $drift[0]['account_number']);
        $this->assertEquals(50.0, $drift[0]['drift'], '', 0.0001);
    }

    public function test_verify_command_fixes_and_audits_drift(): void
    {
        [, $company] = $this->setupCompanyScope();
        $ledger = app(LedgerService::class);

        $journal = $this->postJournal($company, 100);
        $cash = $this->leafAccount($company, '1010');
        $expected = (float) $cash->current_balance;
        $cash->update(['current_balance' => $expected + 25]);

        // Read-only run reports drift without touching it.
        $this->artisan('accounting:verify')->assertExitCode(1);
        $this->assertEquals($expected + 25, (float) $this->leafAccount($company, '1010')->current_balance, '', 0.0001);

        // --fix restores the computed balance and leaves an audit row.
        $this->artisan('accounting:verify', ['--fix' => true])->assertExitCode(1);
        $this->assertEquals($expected, (float) $this->leafAccount($company, '1010')->current_balance, '', 0.0001);

        $audit = AuditLog::withoutGlobalScopes()
            ->where('module', 'accounting_verify')->where('action', 'balance_corrected')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertEquals($expected, (float) $audit->new_values['current_balance'], '', 0.0001);

        $this->assertSame([], $ledger->verifyBalances($company->id));
    }

    // ── A20 ─────────────────────────────────────────────────────────────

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

    public function test_statement_lifecycle_import_match_confirm(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        // Import lines: +100 in (matches journal debit), -30 out, one bad row.
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'csv' => implode("\n", [
                now()->toDateString() . ",POS deposit,100.00,DEP-1",
                now()->toDateString() . ",Bank fee,-30.00",
                "not-a-date,broken,5.00",
            ]),
        ])->assertCreated()
          ->assertJson(['imported' => 2]);

        $this->assertSame(2, $statement->lines()->count());

        // Post a journal that puts 100 into the payment account.
        $journal = $this->postJournal($company, 100);
        $journalLine = $journal->lines->firstWhere('account_id', $account->id);

        // Auto-match: the +100 statement line links to the journal debit;
        // the -30 line finds no credit on this account and stays unmatched.
        $this->actingAs($user)
            ->postJson("accounting/api/reconciliations/{$statement->id}/auto-match")
            ->assertOk();

        $matched = $statement->lines()->whereNotNull('matched_journal_line_id')->firstOrFail();
        $this->assertSame($journalLine->id, $matched->matched_journal_line_id);
        $this->assertSame('auto', $matched->match_type);

        // One-to-one: matching the same journal line again is refused.
        $other = $statement->lines()->whereNull('matched_journal_line_id')->firstOrFail();
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $other->id,
            'journal_line_id' => $journalLine->id,
        ])->assertUnprocessable();

        // Confirm: opening 0 + lines (100 − 30) = 70 ties.
        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/confirm", [
            'closing_balance' => 999, // wrong — must be refused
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

    public function test_manual_match_rejects_draft_journal_line(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->leafAccount($company, '1010');
        $statement = $this->makeStatement($user, $account);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/lines", [
            'csv' => now()->toDateString() . ",Deposit,50.00",
        ])->assertCreated();

        // A draft journal — never posted — still has lines on the account.
        $draft = app(LedgerService::class)->draft([
            'company_id' => $company->id,
            'entry_date' => now()->toDateString(),
            'memo' => 'Unapproved draft',
            'lines' => [
                ['account_id' => $account->id, 'debit' => 50],
                ['account_id' => $this->leafAccount($company, '4100')->id, 'credit' => 50],
            ],
        ]);

        $this->actingAs($user)->postJson("accounting/api/reconciliations/{$statement->id}/match", [
            'recon_line_id' => $statement->lines()->firstOrFail()->id,
            'journal_line_id' => $draft->lines->firstWhere('account_id', $account->id)->id,
        ])->assertUnprocessable();
    }

    public function test_statement_rejects_non_payment_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $revenue = $this->leafAccount($company, '4100'); // not a payment account

        $this->actingAs($user)->postJson('accounting/api/reconciliations', [
            'account_id' => $revenue->id,
            'period_start' => now()->toDateString(),
            'period_end' => now()->toDateString(),
            'opening_balance' => 0,
            'source' => 'bank',
        ])->assertUnprocessable();
    }

    // ── A23 ─────────────────────────────────────────────────────────────

    public function test_manual_journal_stores_fx_fields(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        \DB::table('currencies')->insertOrIgnore(['code' => 'EUR', 'name' => 'Euro']);

        $this->actingAs($user)->postJson('accounting/api/journals', [
            'entry_date' => now()->toDateString(),
            'currency_code' => 'eur', // normalized to upper-case
            'fx_rate' => 1.1,
            'foreign_amount' => 100,
            'lines' => [
                ['account_id' => $this->leafAccount($company, '1010')->id, 'debit' => 110],
                ['account_id' => $this->leafAccount($company, '4100')->id, 'credit' => 110],
            ],
        ])->assertCreated();

        $journal = Journal::withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertSame('EUR', $journal->currency_code);
        $this->assertEquals(1.1, (float) $journal->fx_rate, '', 0.00000001);
        $this->assertEquals(100.0, (float) $journal->foreign_amount, '', 0.0001);
    }

    public function test_manual_journal_rejects_partial_fx(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        \DB::table('currencies')->insertOrIgnore(['code' => 'EUR', 'name' => 'Euro']);

        // Currency without rate/amount — an untraceable conversion.
        $this->actingAs($user)->postJson('accounting/api/journals', [
            'entry_date' => now()->toDateString(),
            'currency_code' => 'EUR',
            'lines' => [
                ['account_id' => $this->leafAccount($company, '1010')->id, 'debit' => 110],
                ['account_id' => $this->leafAccount($company, '4100')->id, 'credit' => 110],
            ],
        ])->assertUnprocessable();
    }

    public function test_payslip_posting_uses_base_twin_and_stamps_fx(): void
    {
        [, $company] = $this->setupCompanyScope();

        $payslip = new \App\Models\HRMbot\Payslip();
        $payslip->forceFill([
            'company_id' => $company->id,
            'currency_code' => 'EUR',
            'currency_code_2' => 'USD', // company base — the twin columns carry base
            'gross_pay' => 100,       // EUR
            'gross_pay_2' => 110,     // USD — the ledger's real figure
            'tax_amount' => 10,
            'tax_amount_2' => 11,
            'net_pay' => 90,
            'net_pay_2' => 99,
        ]);

        $service = app(\Modules\Accounting\Services\PostingService::class);
        $baseTwin = new \ReflectionMethod($service, 'payslipBaseTwin');
        $baseTwin->setAccessible(true);
        $fx = new \ReflectionMethod($service, 'payslipFxEntry');
        $fx->setAccessible(true);

        $this->assertTrue($baseTwin->invoke($service, $payslip, 'USD'));

        $entry = $fx->invoke($service, $payslip, 'USD', true, 100.0);
        $this->assertSame('EUR', $entry['currency_code']);
        $this->assertEquals(1.1, $entry['fx_rate'], '', 0.00000001);
        $this->assertEquals(100.0, $entry['foreign_amount'], '', 0.0001);

        // A base-currency payslip produces no FX record at all.
        $domestic = new \App\Models\HRMbot\Payslip();
        $domestic->forceFill(['currency_code' => 'USD']);
        $this->assertSame([], $fx->invoke($service, $domestic, 'USD', false, 0));
    }
}
