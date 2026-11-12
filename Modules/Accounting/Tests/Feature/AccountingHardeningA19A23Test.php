<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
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
