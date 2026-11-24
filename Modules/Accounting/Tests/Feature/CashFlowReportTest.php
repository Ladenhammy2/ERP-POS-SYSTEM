<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\JournalLine;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class CashFlowReportTest extends TestCase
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

    private function paymentAccount(Company $company, array $attrs = []): Account
    {
        return Account::create(array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'account_number' => '9' . random_int(100, 999), // above seeded chart (5999)
            'name' => 'Till ' . uniqid(),
            'account_type' => 'asset',
            'account_sub_type' => 'cash',
            'is_payment_account' => true,
            'is_active' => true,
        ], $attrs));
    }

    private function accountByNumber(Company $company, string $number): Account
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('account_number', $number)
            ->firstOrFail();
    }

    /**
     * Post a journal directly. $lines: [[account, debit, credit], ...]
     */
    private function postJournal(Company $company, User $user, string $date, string $sourceType, array $lines, array $attrs = []): Journal
    {
        $journal = Journal::create(array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'journal_no' => Journal::generateJournalNo(),
            'entry_date' => $date,
            'source_type' => $sourceType,
            'status' => 'posted',
            'posted_at' => now(),
            'created_by' => $user->id,
        ], $attrs));

        foreach ($lines as [$account, $debit, $credit]) {
            JournalLine::create([
                'journal_id' => $journal->id,
                'account_id' => $account->id,
                'debit' => $debit,
                'credit' => $credit,
            ]);
        }

        return $journal;
    }

    public function test_cash_flow_returns_inflows_outflows_categories_and_closing(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->paymentAccount($company);
        $sales = $this->accountByNumber($company, '4100');
        $expense = $this->accountByNumber($company, '5200');

        // Money in: POS cash sale.
        $this->postJournal($company, $user, '2026-03-05', 'pos_sale', [
            [$cash, 500, 0],
            [$sales, 0, 500],
        ]);
        // Money out: expense payment.
        $this->postJournal($company, $user, '2026-03-10', 'expense_payment', [
            [$expense, 200, 0],
            [$cash, 0, 200],
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/cash-flow?from=2026-03-01&to=2026-03-31');

        $res->assertOk()
            ->assertJsonStructure(['accounts', 'categories', 'data', 'totals' => ['opening', 'inflow', 'outflow', 'net', 'closing']]);

        $totals = $res->json('totals');
        $this->assertEquals(0, $totals['opening']);
        $this->assertEquals(500, $totals['inflow']);
        $this->assertEquals(200, $totals['outflow']);
        $this->assertEquals(300, $totals['net']);
        $this->assertEquals(300, $totals['closing']);

        $categories = collect($res->json('categories'))->keyBy('key');
        $this->assertEquals(500, $categories['pos_sale']['inflow']);
        $this->assertEquals(200, $categories['expense_payment']['outflow']);
        $this->assertEquals('POS Sales', $categories['pos_sale']['label']);

        $rows = collect($res->json('data'));
        $this->assertCount(2, $rows);
        $this->assertEquals(500, $rows->firstWhere('source_type', 'pos_sale')['money_in']);
        $this->assertEquals(200, $rows->firstWhere('source_type', 'expense_payment')['money_out']);

        // Payment accounts listed = 6 seeded tender accounts + our new one;
        // revenue/expense accounts are never listed.
        $accounts = collect($res->json('accounts'));
        $this->assertCount(7, $accounts);
        $this->assertTrue($accounts->contains('account_id', $cash->id));
        $this->assertFalse($accounts->contains('account_id', $sales->id));
    }

    public function test_prior_movements_become_opening_balance(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->paymentAccount($company);
        $sales = $this->accountByNumber($company, '4100');

        $this->postJournal($company, $user, '2026-02-15', 'pos_sale', [
            [$cash, 800, 0],
            [$sales, 0, 800],
        ]);
        $this->postJournal($company, $user, '2026-03-05', 'pos_sale', [
            [$cash, 300, 0],
            [$sales, 0, 300],
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/cash-flow?from=2026-03-01&to=2026-03-31');

        $totals = $res->json('totals');
        $this->assertEquals(800, $totals['opening']);
        $this->assertEquals(300, $totals['inflow']);
        $this->assertEquals(0, $totals['outflow']);
        $this->assertEquals(1100, $totals['closing']);
        $this->assertCount(1, $res->json('data'));
    }

    public function test_fund_transfer_between_payment_accounts_nets_zero(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->paymentAccount($company, ['name' => 'Till A']);
        $bank = $this->paymentAccount($company, ['name' => 'Bank', 'account_sub_type' => 'bank']);

        $this->postJournal($company, $user, '2026-03-05', 'fund_transfer', [
            [$bank, 300, 0],
            [$cash, 0, 300],
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/cash-flow?from=2026-03-01&to=2026-03-31');

        $totals = $res->json('totals');
        $this->assertEquals(300, $totals['inflow']);
        $this->assertEquals(300, $totals['outflow']);
        $this->assertEquals(0, $totals['net']);
        $this->assertEquals(0, $totals['closing']);

        $byAccount = collect($res->json('accounts'))->keyBy('account_id');
        $this->assertEquals(300, $byAccount[$bank->id]['inflow']);
        $this->assertEquals(300, $byAccount[$cash->id]['outflow']);
        $this->assertEquals(300, $byAccount[$bank->id]['closing']);
        $this->assertEquals(-300, $byAccount[$cash->id]['closing']);
    }

    public function test_company_isolation(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->paymentAccount($company);
        $sales = $this->accountByNumber($company, '4100');
        $this->postJournal($company, $user, '2026-03-05', 'pos_sale', [
            [$cash, 100, 0],
            [$sales, 0, 100],
        ]);

        // Another company with its own payment account and journal.
        $other = Company::create(['name' => 'Other', 'is_active' => true, 'default_currency_code' => 'USD']);
        AccountingSeeder::seedForCompany($other->id);
        $otherCash = $this->paymentAccount($other);
        $otherSales = Account::withoutGlobalScopes()->where('company_id', $other->id)->where('account_number', '4100')->firstOrFail();
        $this->postJournal($other, $user, '2026-03-05', 'pos_sale', [
            [$otherCash, 9999, 0],
            [$otherSales, 0, 9999],
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/cash-flow?from=2026-03-01&to=2026-03-31');

        $this->assertEquals(100, $res->json('totals.inflow'));
        $this->assertCount(1, $res->json('data'));
        $accounts = collect($res->json('accounts'));
        $this->assertTrue($accounts->contains('account_id', $cash->id));
        $this->assertFalse($accounts->contains('account_id', $otherCash->id));
    }

    public function test_branch_filter(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'DT', 'is_active' => true]);
        $cash = $this->paymentAccount($company);
        $sales = $this->accountByNumber($company, '4100');

        $this->postJournal($company, $user, '2026-03-05', 'pos_sale', [
            [$cash, 100, 0],
            [$sales, 0, 100],
        ], ['branch_id' => $branch->id]);
        $this->postJournal($company, $user, '2026-03-06', 'pos_sale', [
            [$cash, 50, 0],
            [$sales, 0, 50],
        ]); // head office (null branch)

        $res = $this->actingAs($user)->getJson("accounting/api/accounting/reports/cash-flow?from=2026-03-01&to=2026-03-31&branch_id={$branch->id}");

        $this->assertEquals(100, $res->json('totals.inflow'));
        $this->assertCount(1, $res->json('data'));
    }

    public function test_voided_journal_and_its_reversal_net_to_zero(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->paymentAccount($company);
        $sales = $this->accountByNumber($company, '4100');

        $this->postJournal($company, $user, '2026-03-05', 'pos_sale', [
            [$cash, 100, 0],
            [$sales, 0, 100],
        ]);
        $dead = $this->postJournal($company, $user, '2026-03-06', 'pos_sale', [
            [$cash, 700, 0],
            [$sales, 0, 700],
        ]);

        // The real void path — the original flips to 'voided' while a posted
        // mirror reversal is created. Reports count BOTH legs, so the pair
        // cancels instead of leaving a one-sided negative.
        app(\Modules\Accounting\Services\LedgerService::class)
            ->reverse($dead->load('lines'), 'test void');

        // Unbounded window: inflow counts the live 100 + the voided original's
        // 700, outflow counts the reversal's 700 — net cash moved is 100.
        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/cash-flow');

        $this->assertEquals(800, $res->json('totals.inflow'));
        $this->assertEquals(700, $res->json('totals.outflow'));
        $this->assertEquals(100, $res->json('totals.net'));
        $this->assertEquals(100, $res->json('totals.closing'));
    }

    public function test_account_filter_scopes_to_one_payment_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->paymentAccount($company, ['name' => 'Till']);
        $bank = $this->paymentAccount($company, ['name' => 'Bank', 'account_sub_type' => 'bank']);
        $sales = $this->accountByNumber($company, '4100');

        $this->postJournal($company, $user, '2026-03-05', 'pos_sale', [
            [$cash, 100, 0],
            [$sales, 0, 100],
        ]);
        $this->postJournal($company, $user, '2026-03-06', 'pos_sale', [
            [$bank, 400, 0],
            [$sales, 0, 400],
        ]);

        $res = $this->actingAs($user)->getJson("accounting/api/accounting/reports/cash-flow?from=2026-03-01&to=2026-03-31&account_id={$cash->id}");

        $this->assertCount(1, $res->json('accounts'));
        $this->assertEquals(100, $res->json('totals.inflow'));
        $this->assertCount(1, $res->json('data'));
    }

    public function test_non_payment_account_journals_do_not_appear(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $this->paymentAccount($company); // exists but untouched
        $sales = $this->accountByNumber($company, '4100');
        $receivable = $this->accountByNumber($company, '1100');

        // Credit sale — no payment account line.
        $this->postJournal($company, $user, '2026-03-05', 'pos_sale', [
            [$receivable, 100, 0],
            [$sales, 0, 100],
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/cash-flow?from=2026-03-01&to=2026-03-31');

        $this->assertEquals(0, $res->json('totals.inflow'));
        $this->assertCount(0, $res->json('data'));
    }

    public function test_requires_authentication(): void
    {
        $this->getJson('accounting/api/accounting/reports/cash-flow')->assertUnauthorized();
    }
}
