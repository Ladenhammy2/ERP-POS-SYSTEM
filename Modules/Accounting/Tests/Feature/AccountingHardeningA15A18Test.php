<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\AccountMapping;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\PostingFailure;
use Modules\Accounting\Notifications\AccountingPostingFailedNotification;
use Modules\Accounting\Services\LedgerService;
use Modules\Accounting\Services\PostingService;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * A15: register pay-in/pay-out map to dedicated equity accounts
 *     (3110 contributions / 3120 drawings), not the generic 3100 line.
 * A16: posting failures alert accounting managers by notification+mail,
 *     throttled to once per failure per day.
 * A17: accounting:repair voids orphan journals via reversal — posted data
 *     is never hard-deleted; orphan reversals are reported, not removed.
 * A18: voiding a journal requires a reason (stored in audit + reversal
 *     memo); every data export writes an audit row.
 */
class AccountingHardeningA15A18Test extends TestCase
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

    private function mappingAccountNumber(Company $company, string $key): string
    {
        $mapping = AccountMapping::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('key', $key)
            ->whereNull('branch_id')
            ->firstOrFail();

        return Account::withoutGlobalScopes()->findOrFail($mapping->account_id)->account_number;
    }

    private function orphanJournal(Company $company, string $date): Journal
    {
        $cash = $this->leafAccount($company, '1010');
        $revenue = $this->leafAccount($company, '4100');

        return app(LedgerService::class)->post([
            'company_id' => $company->id,
            'entry_date' => $date,
            'source_type' => 'pos_sale',
            'source_id' => 99999, // no such sale — a true orphan
            'memo' => 'Orphan entry',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 100],
                ['account_id' => $revenue->id, 'credit' => 100],
            ],
        ]);
    }

    // ── A15 ─────────────────────────────────────────────────────────────

    public function test_register_payin_payout_map_to_dedicated_equity_accounts(): void
    {
        [, $company] = $this->setupCompanyScope();

        $this->assertSame('3110', $this->mappingAccountNumber($company, 'register.payin'));
        $this->assertSame('3120', $this->mappingAccountNumber($company, 'register.payout'));

        foreach (['3110', '3120'] as $number) {
            $account = $this->leafAccount($company, $number);
            $this->assertSame('equity', $account->account_type);
            $this->assertFalse(str_ends_with((string) $account->account_sub_type, '_group'));
            $this->assertTrue((bool) $account->is_active);
        }
    }

    // ── A16 ─────────────────────────────────────────────────────────────

    public function test_posting_failure_alerts_accounting_managers_once(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        // A plain member without accounting.manage must NOT be alerted.
        $bystander = User::factory()->create(['role' => 'employee']);
        $bystander->companies()->attach($company);

        Notification::fake();

        $service = app(PostingService::class);
        $record = new \ReflectionMethod($service, 'recordFailure');
        $record->setAccessible(true);
        $record->invoke($service, 'pos_sale', 1, $company->id, new \RuntimeException('boom'));

        Notification::assertSentTo($user, AccountingPostingFailedNotification::class);
        Notification::assertNotSentTo($bystander, AccountingPostingFailedNotification::class);

        $failure = PostingFailure::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('source_type', 'pos_sale')->firstOrFail();
        $this->assertNotNull($failure->notified_at);

        // Same failure re-arming inside the throttle window stays silent.
        Notification::fake();
        $record->invoke($service, 'pos_sale', 1, $company->id, new \RuntimeException('boom again'));
        Notification::assertNothingSent();
    }

    // ── A17 ─────────────────────────────────────────────────────────────

    public function test_repair_voids_orphan_instead_of_deleting(): void
    {
        [, $company] = $this->setupCompanyScope();

        $journal = $this->orphanJournal($company, now()->toDateString());

        $this->artisan('accounting:repair')->assertExitCode(0);

        $journal->refresh();
        $this->assertSame('voided', $journal->status, 'Orphan must be voided, not deleted');
        $this->assertNotNull($journal->reversed_by_journal_id);

        $reversal = Journal::withoutGlobalScopes()->findOrFail($journal->reversed_by_journal_id);
        $this->assertSame('journal_reversal', $reversal->source_type);
        $this->assertSame('posted', $reversal->status);

        // Balances unwound by the posted reversal, not by row deletion.
        $this->assertEquals(0.0, (float) $this->leafAccount($company, '1010')->current_balance, '', 0.0001);
        $this->assertEquals(0.0, (float) $this->leafAccount($company, '4100')->current_balance, '', 0.0001);
    }

    public function test_repair_lists_orphan_reversals_without_touching_them(): void
    {
        [, $company] = $this->setupCompanyScope();

        // A reversal whose target journal is gone — surviving audit trail.
        $orphan = $this->orphanJournal($company, now()->toDateString());
        $reversal = app(LedgerService::class)->reverse(
            $orphan->load('lines'),
            'Reversal of a later-deleted original'
        );
        $orphan->delete(); // simulate the pre-A17 hard delete of the original

        $this->artisan('accounting:repair')->assertExitCode(0);

        $reversal->refresh();
        $this->assertSame('posted', $reversal->status, 'Orphan reversal is the audit trail — must stay');
    }

    public function test_repair_skips_orphans_in_closed_periods(): void
    {
        [, $company] = $this->setupCompanyScope();

        $journal = $this->orphanJournal($company, '2026-02-10');
        \Modules\Accounting\Models\AccPeriod::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'year' => 2026, 'month' => 2, 'closed_at' => now(),
        ]);

        $this->artisan('accounting:repair')->assertExitCode(0);

        $this->assertSame('posted', $journal->fresh()->status,
            'Closed-period orphan is filed data — not touched by cleanup');
    }

    // ── A18 ─────────────────────────────────────────────────────────────

    public function test_void_requires_reason_and_records_it(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $journal = $this->orphanJournal($company, now()->toDateString());

        $this->actingAs($user)
            ->postJson("accounting/api/journals/{$journal->id}/void", [])
            ->assertUnprocessable();

        $this->actingAs($user)
            ->postJson("accounting/api/journals/{$journal->id}/void", [
                'reason' => 'Duplicate entry booked in error',
            ])
            ->assertOk();

        $journal->refresh();
        $this->assertSame('voided', $journal->status);

        $reversal = Journal::withoutGlobalScopes()->findOrFail($journal->reversed_by_journal_id);
        $this->assertStringContainsString('Duplicate entry booked in error', (string) $reversal->memo);

        $audit = AuditLog::withoutGlobalScopes()
            ->where('module', 'accounting_journal')->where('action', 'voided')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame('Duplicate entry booked in error', $audit->new_values['reason']);
    }

    public function test_export_writes_audit_row(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $this->orphanJournal($company, now()->toDateString());

        $this->actingAs($user)
            ->get('accounting/api/journals?export=csv')
            ->assertOk();

        $audit = AuditLog::withoutGlobalScopes()
            ->where('module', 'data_export')->where('action', 'exported')->latest('id')->first();
        $this->assertNotNull($audit, 'Every export must be audited');
        $this->assertSame('journals', $audit->subject_name);
        $this->assertSame('csv', $audit->new_values['format']);
        $this->assertSame($user->id, $audit->user_id);
    }
}
