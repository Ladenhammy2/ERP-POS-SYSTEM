<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Exceptions\ClosedAccountingPeriodException;
use Modules\Accounting\Models\AccPeriod;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\LedgerService;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Supplier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * A1: purchase_payments.branch_id exists and the integrity monitor survives
 *     source scans (previously 500'd on the missing column).
 * A2: voiding a journal inside a closed period is rejected — closed periods
 *     are immutable; corrections post in the open period.
 * A3: raw-DB report endpoints enforce branch scoping (assertCanAccess on an
 *     explicit ?branch_id= and accessibleIds narrowing for restricted users).
 */
class AccountingHardeningA1A3Test extends TestCase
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

    private function restrictedUser(Company $company, Branch $assigned, string $permission): User
    {
        $role = Role::create(['name' => 'Scoped', 'code' => 'scoped' . uniqid(), 'status' => 'active']);
        $role->permissions()->attach(
            Permission::firstOrCreate(['code' => $permission], ['name' => $permission, 'status' => 'active'])
        );

        $user = User::factory()->create(['role' => $role->code]);
        $user->companies()->attach($company);
        $user->branches()->attach($assigned->id);

        return $user;
    }

    private function journalIn(Company $company, ?int $branchId, float $amount, string $date): Journal
    {
        $cash = Account::withoutGlobalScopes()->where('company_id', $company->id)->where('account_number', '1010')->firstOrFail();
        $revenue = Account::withoutGlobalScopes()->where('company_id', $company->id)->where('account_number', '4100')->firstOrFail();

        return app(LedgerService::class)->post([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'entry_date' => $date,
            'memo' => 'Test entry',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => $amount],
                ['account_id' => $revenue->id, 'credit' => $amount],
            ],
        ]);
    }

    // ── A1 ───────────────────────────────────────────────────────────────

    /** The purchase_payment scan previously 500'd the whole monitor on a
     *  missing branch_id column — the endpoint must respond cleanly. */
    public function test_integrity_monitor_scans_without_error(): void
    {
        [$user] = $this->setupCompanyScope();

        $this->actingAs($user)
            ->getJson('accounting/api/accounting/integrity/unposted')
            ->assertOk()
            ->assertJsonStructure(['data' => ['unposted', 'suspense', 'unposted_count']]);
    }

    /** Supplier payments carry a branch and surface in the monitor. */
    public function test_purchase_payment_is_branch_attributed_and_monitored(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Depot', 'is_active' => true]);

        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Sup', 'code' => 'SUP-' . uniqid()]);
        $po = PurchaseOrder::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'po_number' => 'PO-' . uniqid(),
            'supplier_id' => $supplier->id,
            'status' => 'FULLY_RECEIVED',
            'order_date' => '2026-08-01',
            'grand_total' => 100,
            'payment_status' => 'UNPAID',
            'total_paid' => 0,
            'balance_due' => 100,
        ]);

        $payment = PurchasePayment::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'payment_no' => 'PAY-' . uniqid(),
            'purchase_order_id' => $po->id,
            'payment_date' => '2026-08-02',
            'amount' => 100,
            'payment_method' => 'CASH',
        ]);

        $this->assertSame($branch->id, $payment->fresh()->branch_id);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/integrity/unposted');
        $res->assertOk();

        $issue = collect($res->json('data.unposted'))->firstWhere('source_type', 'purchase_payment');
        $this->assertNotNull($issue);
        $this->assertSame($payment->id, $issue['source_id']);
        $this->assertSame($branch->id, $issue['branch_id']);
    }

    // ── A2 ───────────────────────────────────────────────────────────────

    /** A journal inside a closed period cannot be voided — the correction
     *  must be posted in the current period instead. */
    public function test_reverse_rejects_journal_in_closed_period(): void
    {
        [, $company] = $this->setupCompanyScope();

        $journal = $this->journalIn($company, null, 100, '2026-01-15');
        AccPeriod::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'year' => 2026, 'month' => 1,
            'closed_at' => now(),
        ]);

        $this->expectException(ClosedAccountingPeriodException::class);
        app(LedgerService::class)->reverse($journal->load('lines'));
    }

    /** Same rule through the HTTP void endpoint. */
    public function test_void_endpoint_rejects_closed_period_journal(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $journal = $this->journalIn($company, null, 100, '2026-02-10');
        AccPeriod::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'year' => 2026, 'month' => 2,
            'closed_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson("accounting/api/journals/{$journal->id}/void", [
                'reason' => 'Correcting a misposted entry',
            ])
            ->assertStatus(422);

        // The original survives untouched — the closed period is intact.
        $this->assertSame('posted', $journal->fresh()->status);
    }

    // ── A3 ───────────────────────────────────────────────────────────────

    /** An explicit ?branch_id= outside the user's access is rejected on the
     *  raw-DB report endpoints (previously silently honoured). */
    public function test_reports_reject_foreign_branch_id(): void
    {
        [, $company] = $this->setupCompanyScope();
        $assigned = Branch::create(['company_id' => $company->id, 'name' => 'Mine', 'is_active' => true]);
        $foreign = Branch::create(['company_id' => $company->id, 'name' => 'Theirs', 'is_active' => true]);
        $user = $this->restrictedUser($company, $assigned, 'accounting.reports');
        $this->assertSame([$assigned->id], $user->accessibleBranchIds($company->id));

        foreach (['trial-balance', 'profit-loss', 'balance-sheet', 'ledger', 'cash-flow'] as $report) {
            $this->actingAs($user)
                ->getJson("accounting/api/accounting/reports/{$report}?branch_id={$foreign->id}")
                ->assertForbidden();
        }
    }

    /** Without a filter a restricted user is narrowed to their branches —
     *  journals posted in a foreign branch are invisible to them. */
    public function test_trial_balance_scopes_to_accessible_branches(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $assigned = Branch::create(['company_id' => $company->id, 'name' => 'Mine', 'is_active' => true]);
        $foreign = Branch::create(['company_id' => $company->id, 'name' => 'Theirs', 'is_active' => true]);

        $this->journalIn($company, $assigned->id, 50, '2026-08-01');
        $this->journalIn($company, $foreign->id, 100, '2026-08-01');

        $user = $this->restrictedUser($company, $assigned, 'accounting.reports');

        $scoped = collect($this->actingAs($user)->getJson('accounting/api/accounting/reports/trial-balance')->json('data'));
        $cash = $scoped->firstWhere('account_number', '1010');
        $this->assertSame(50.0, (float) $cash['total_debit']);

        $full = collect($this->actingAs($admin)->getJson('accounting/api/accounting/reports/trial-balance')->json('data'));
        $this->assertSame(150.0, (float) $full->firstWhere('account_number', '1010')['total_debit']);
    }
}
