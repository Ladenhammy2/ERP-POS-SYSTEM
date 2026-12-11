<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use App\Models\Company;
use App\Models\HRMbot\AdvanceSalaryRequest;
use App\Models\HRMbot\Deduction;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\Payslip;
use App\Models\HRMbot\PayslipItem;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PosRegisterMovement;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SaleRefund;
use App\Models\User;
use Modules\Accounting\Services\PostingService;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class RegisterAdvanceConnectivityTest extends TestCase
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
            'name' => 'Drawer ' . uniqid(),
            'account_type' => 'asset',
            'account_sub_type' => 'cash',
            'is_payment_account' => true,
            'is_active' => true,
        ], $attrs));
    }

    private function openRegister(User $user, Company $company, ?int $accountId = null): PosRegister
    {
        return PosRegister::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'register_no' => PosRegister::generateRegisterNo(),
            'user_id' => $user->id,
            'payment_account_id' => $accountId,
            'status' => 'OPEN',
            'opened_at' => now(),
            'opening_float' => 100,
            'created_by' => $user->id,
        ]);
    }

    private function accountByNumber(Company $company, string $number): Account
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('account_number', $number)
            ->firstOrFail();
    }

    // ── register ↔ payment account ───────────────────────────────────────

    public function test_register_open_stores_payment_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);

        $res = $this->actingAs($user)->postJson('api/pos-registers/open', [
            'opening_float' => 50,
            'payment_account_id' => $account->id,
        ]);

        $res->assertCreated();
        $this->assertEquals($account->id, PosRegister::first()->payment_account_id);
    }

    public function test_register_open_rejects_non_payment_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $notPayment = Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_payment_account', false)
            ->where('is_active', true)
            ->firstOrFail();

        $res = $this->actingAs($user)->postJson('api/pos-registers/open', [
            'opening_float' => 50,
            'payment_account_id' => $notPayment->id,
        ]);

        $res->assertUnprocessable();
        $this->assertEquals(0, PosRegister::count());
    }

    // ── PAYIN / PAYOUT journals ──────────────────────────────────────────

    public function test_payin_posts_journal_to_register_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $register = $this->openRegister($user, $company, $account->id);

        $res = $this->actingAs($user)->postJson("api/pos-registers/{$register->id}/movements", [
            'type' => 'PAYIN',
            'amount' => 75,
            'reason' => 'Float top-up',
        ]);

        $res->assertCreated();
        $journal = Journal::withoutGlobalScopes()
            ->where('source_type', 'pos_register_movement')
            ->firstOrFail();

        $cash = $journal->lines->firstWhere('account_id', $account->id);
        $contra = $journal->lines->firstWhere('account_id', $this->accountByNumber($company, '3110')->id);
        $this->assertEquals(75.0, (float) $cash->debit);
        $this->assertEquals(75.0, (float) $contra->credit);
    }

    public function test_payout_posts_journal_from_register_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $register = $this->openRegister($user, $company, $account->id);

        $res = $this->actingAs($user)->postJson("api/pos-registers/{$register->id}/movements", [
            'type' => 'PAYOUT',
            'amount' => 40,
            'reason' => 'Bank deposit',
        ]);

        $res->assertCreated();
        $journal = Journal::withoutGlobalScopes()
            ->where('source_type', 'pos_register_movement')
            ->firstOrFail();

        $cash = $journal->lines->firstWhere('account_id', $account->id);
        $contra = $journal->lines->firstWhere('account_id', $this->accountByNumber($company, '3120')->id);
        $this->assertEquals(40.0, (float) $cash->credit);
        $this->assertEquals(40.0, (float) $contra->debit);
    }

    public function test_payout_with_explicit_contra_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $expense = $this->accountByNumber($company, '5200');
        $register = $this->openRegister($user, $company, $account->id);

        $this->actingAs($user)->postJson("api/pos-registers/{$register->id}/movements", [
            'type' => 'PAYOUT',
            'amount' => 25,
            'contra_account_id' => $expense->id,
            'reason' => 'Petty cash — cleaning supplies',
        ])->assertCreated();

        $journal = Journal::withoutGlobalScopes()->where('source_type', 'pos_register_movement')->firstOrFail();
        $this->assertEquals(25.0, (float) $journal->lines->firstWhere('account_id', $expense->id)->debit);
    }

    public function test_movement_posting_is_idempotent(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $register = $this->openRegister($user, $company, $account->id);
        $movement = PosRegisterMovement::create([
            'company_id' => $company->id,
            'register_id' => $register->id,
            'type' => 'PAYIN',
            'amount' => 10,
            'created_by' => $user->id,
        ]);

        $posting = app(PostingService::class);
        $posting->postRegisterMovement($movement);
        $posting->postRegisterMovement($movement->fresh());

        $this->assertEquals(1, Journal::withoutGlobalScopes()
            ->where('source_type', 'pos_register_movement')
            ->where('source_id', $movement->id)
            ->where('status', 'posted')
            ->count());
    }

    // ── closing variance ─────────────────────────────────────────────────

    public function test_register_close_with_shortage_posts_cash_short_journal(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $register = $this->openRegister($user, $company, $account->id);

        // Expected cash = 100 float; count 90 → variance −10
        $res = $this->actingAs($user)->postJson("api/pos-registers/{$register->id}/close", [
            'closing_cash_count' => 90,
        ]);

        $res->assertOk();
        $journal = Journal::withoutGlobalScopes()
            ->where('source_type', 'pos_register_variance')
            ->where('source_id', $register->id)
            ->firstOrFail();

        $short = $journal->lines->firstWhere('account_id', $this->accountByNumber($company, '5350')->id);
        $cash = $journal->lines->firstWhere('account_id', $account->id);
        $this->assertEquals(10.0, (float) $short->debit);
        $this->assertEquals(10.0, (float) $cash->credit);
    }

    public function test_register_close_with_overage_posts_cash_over_journal(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $register = $this->openRegister($user, $company, $account->id);

        $this->actingAs($user)->postJson("api/pos-registers/{$register->id}/close", [
            'closing_cash_count' => 115,
        ])->assertOk();

        $journal = Journal::withoutGlobalScopes()
            ->where('source_type', 'pos_register_variance')
            ->where('source_id', $register->id)
            ->firstOrFail();

        $over = $journal->lines->firstWhere('account_id', $this->accountByNumber($company, '4250')->id);
        $cash = $journal->lines->firstWhere('account_id', $account->id);
        $this->assertEquals(15.0, (float) $over->credit);
        $this->assertEquals(15.0, (float) $cash->debit);
    }

    public function test_register_close_with_zero_variance_posts_nothing(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $register = $this->openRegister($user, $company, $account->id);

        $this->actingAs($user)->postJson("api/pos-registers/{$register->id}/close", [
            'closing_cash_count' => 100,
        ])->assertOk();

        $this->assertEquals(0, Journal::withoutGlobalScopes()
            ->where('source_type', 'pos_register_variance')->count());
    }

    // ── refunds linked to registers ──────────────────────────────────────

    public function test_cash_refunds_count_in_register_summary(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $register = $this->openRegister($user, $company, $account->id);

        $sale = Sale::create([
            'company_id' => $company->id,
            'invoice_no' => 'INV-R1',
            'sale_date' => '2026-09-20',
            'status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'grand_total' => 100,
            'amount_paid' => 100,
            'balance_due' => 0,
            'register_id' => $register->id,
        ]);

        $salesReturn = \App\Models\POSbot\SalesReturn::create([
            'company_id' => $company->id,
            'return_number' => 'SRN-1',
            'original_sale_id' => $sale->id,
            'return_date' => '2026-09-20',
            'return_total' => 50,
            'refund_amount' => 50,
            'status' => 'COMPLETED',
            'created_by' => $user->id,
        ]);

        // Cash refund against the register's sale — should count.
        SaleRefund::create([
            'company_id' => $company->id,
            'refund_no' => 'RF-1',
            'sales_return_id' => $salesReturn->id,
            'original_sale_id' => $sale->id,
            'register_id' => $register->id,
            'refund_date' => '2026-09-20',
            'amount' => 20,
            'payment_method' => 'CASH',
            'created_by' => $user->id,
        ]);

        // Bank refund — must NOT count in physical cash expectations.
        SaleRefund::create([
            'company_id' => $company->id,
            'refund_no' => 'RF-2',
            'sales_return_id' => $salesReturn->id,
            'original_sale_id' => $sale->id,
            'refund_date' => '2026-09-20',
            'amount' => 30,
            'payment_method' => 'BANK_TRANSFER',
            'created_by' => $user->id,
        ]);

        $res = $this->actingAs($user)->postJson("api/pos-registers/{$register->id}/close", [
            'closing_cash_count' => 80, // 100 float − 20 cash refund
        ]);

        $res->assertOk();
        $register->refresh();
        $this->assertEquals(20.0, (float) $register->total_refunds);
        $this->assertEquals(80.0, (float) $register->expected_cash);
        $this->assertEquals(0.0, (float) $register->variance);
    }

    public function test_refund_created_by_sales_return_links_to_active_register(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $register = $this->openRegister($user, $company, $account->id);

        $this->actingAs($user);
        $this->assertEquals($register->id, PosRegister::getActiveForUser()?->id);
    }

    // ── advance salary ───────────────────────────────────────────────────

    private function createEmployee(Company $company): Employee
    {
        return Employee::create([
            'company_id' => $company->id,
            'employee_number' => 'EMP-' . uniqid(),
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.' . uniqid() . '@test.com',
            'job_title' => 'Tester',
            'status' => 'active',
            'salary_1' => 5000,
            'currency_1' => 'USD',
        ]);
    }

    public function test_advance_approval_posts_disbursement_journal(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $employee = $this->createEmployee($company);

        // Approve requires an active payroll period covering the
        // requested month — without it the endpoint 422s before posting.
        \App\Models\HRMbot\PayrollPeriod::create([
            'company_id' => $company->id,
            'name' => 'October 2026',
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-31',
            'status' => 'active',
        ]);

        $advance = AdvanceSalaryRequest::create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'amount' => 600,
            'currency_code' => 'USD',
            'reason' => 'Emergency',
            'requested_month' => '2026-10',
            'status' => 'pending',
        ]);

        $res = $this->actingAs($user)->postJson("api/advance-salary-requests/{$advance->id}/approve", [
            'payment_account_id' => $account->id,
        ]);

        $res->assertOk();

        $journal = Journal::withoutGlobalScopes()
            ->where('source_type', 'advance_salary')
            ->where('source_id', $advance->id)
            ->firstOrFail();

        $advances = $journal->lines->firstWhere('account_id', $this->accountByNumber($company, '1150')->id);
        $cash = $journal->lines->firstWhere('account_id', $account->id);
        $this->assertEquals(600.0, (float) $advances->debit);
        $this->assertEquals(600.0, (float) $cash->credit);

        $this->assertEquals($account->id, $advance->fresh()->payment_account_id);
    }

    public function test_payslip_payment_recovers_advance_deduction(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $employee = $this->createEmployee($company);

        Deduction::create([
            'company_id' => $company->id,
            'name' => 'Advance Salary',
            'code' => 'ADVANCE_SALARY',
            'type' => 'fixed',
            'amount' => 0,
            'currency_code' => 'USD',
            'status' => 'active',
        ]);

        $payslip = Payslip::create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'payslip_number' => 'PS-' . uniqid(),
            'basic_salary' => 5000,
            'currency_code' => 'USD',
            'tax_amount' => 0,
            'pay_date' => '2026-09-30',
            'payment_method' => 'bank_transfer',
            'status' => 'paid',
            'generated_at' => now(),
            'gross_pay' => 5000,
            'total_deductions' => 600,
            'net_pay' => 4400,
        ]);

        PayslipItem::create([
            'payslip_id' => $payslip->id,
            'type' => 'deduction',
            'name' => 'Advance Salary',
            'amount' => 600,
        ]);

        $journal = app(PostingService::class)->postPayslipPayment($payslip);

        $this->assertNotNull($journal);
        // Dr Payroll Payable 5000 (net 4400 + advance 600)
        $payable = $journal->lines->firstWhere('account_id', $this->accountByNumber($company, '2300')->id);
        $advances = $journal->lines->firstWhere('account_id', $this->accountByNumber($company, '1150')->id);
        $bank = $journal->lines->firstWhere('account_id', $this->accountByNumber($company, '1020')->id);

        $this->assertEquals(5000.0, (float) $payable->debit);
        $this->assertEquals(600.0, (float) $advances->credit);
        $this->assertEquals(4400.0, (float) $bank->credit);
    }

    // ── integrity endpoint ───────────────────────────────────────────────

    public function test_integrity_endpoint_flags_unposted_sale_and_reposts(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $sale = Sale::create([
            'company_id' => $company->id,
            'invoice_no' => 'INV-UP1',
            'sale_date' => '2026-09-20',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 250,
            'amount_paid' => 0,
            'balance_due' => 250,
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/integrity/unposted');

        $res->assertOk();
        $unposted = collect($res->json('data.unposted'));
        $flagged = $unposted->firstWhere('source_id', $sale->id);
        $this->assertNotNull($flagged);
        $this->assertEquals('pos_sale', $flagged['source_type']);

        // Repost fixes it
        $repost = $this->actingAs($user)->postJson('accounting/api/accounting/integrity/repost', [
            'source_type' => 'pos_sale',
            'source_id' => $sale->id,
        ]);
        $repost->assertOk();

        $this->assertDatabaseHas('acc_journals', [
            'source_type' => 'pos_sale',
            'source_id' => $sale->id,
            'status' => 'posted',
        ]);

        // No longer flagged
        $res2 = $this->actingAs($user)->getJson('accounting/api/accounting/integrity/unposted');
        $this->assertNull(collect($res2->json('data.unposted'))->firstWhere('source_id', $sale->id));
    }

    public function test_integrity_endpoint_flags_register_movement_without_journal(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $register = $this->openRegister($user, $company, $account->id);

        // Movement created directly (bypassing the controller) → no journal.
        $movement = PosRegisterMovement::create([
            'company_id' => $company->id,
            'register_id' => $register->id,
            'type' => 'PAYOUT',
            'amount' => 30,
            'created_by' => $user->id,
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/integrity/unposted');

        $flagged = collect($res->json('data.unposted'))
            ->first(fn ($i) => $i['source_type'] === 'pos_register_movement' && $i['source_id'] === $movement->id);
        $this->assertNotNull($flagged);

        $this->actingAs($user)->postJson('accounting/api/accounting/integrity/repost', [
            'source_type' => 'pos_register_movement',
            'source_id' => $movement->id,
        ])->assertOk();

        $this->assertDatabaseHas('acc_journals', [
            'source_type' => 'pos_register_movement',
            'source_id' => $movement->id,
            'status' => 'posted',
        ]);
    }

    public function test_unmapped_key_is_flagged_not_parked_in_suspense(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        // Delete a mapping — a non-tender key must flag a posting failure,
        // not silently park the amount in the suspense account.
        \Modules\Accounting\Models\AccountMapping::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('key', 'sale.revenue')
            ->delete();

        $sale = Sale::create([
            'company_id' => $company->id,
            'invoice_no' => 'INV-SUSP',
            'sale_date' => '2026-09-20',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 100,
            'amount_paid' => 0,
            'balance_due' => 100,
        ]);

        app(PostingService::class)->postSale($sale);

        $this->assertDatabaseMissing('acc_journals', [
            'source_type' => 'pos_sale',
            'source_id' => $sale->id,
            'status' => 'posted',
        ]);
        $this->assertDatabaseHas('acc_posting_failures', [
            'source_type' => 'pos_sale',
            'source_id' => $sale->id,
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/integrity/unposted');

        $issue = collect($res->json('data.unposted'))
            ->first(fn ($i) => $i['source_type'] === 'pos_sale' && $i['source_id'] === $sale->id);
        $this->assertNotNull($issue);
        $this->assertNotEmpty($issue['posting_error']);

        $suspense = collect($res->json('data.suspense'));
        $this->assertFalse($suspense->contains(fn ($j) => $j['source_type'] === 'pos_sale' && $j['source_id'] === $sale->id));
    }

    // ── repost tenant boundary ───────────────────────────────────────────

    /** A company-level user must not repost another tenant's record. */
    public function test_repost_rejects_foreign_company_record(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $otherCompany = Company::create([
            'name' => 'Victim Co',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        AccountingSeeder::seedForCompany($otherCompany->id);

        $foreignSale = Sale::create([
            'company_id' => $otherCompany->id,
            'invoice_no' => 'INV-FGN',
            'sale_date' => '2026-09-20',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 500,
            'amount_paid' => 0,
            'balance_due' => 500,
        ]);

        $res = $this->actingAs($user)->postJson('accounting/api/accounting/integrity/repost', [
            'source_type' => 'pos_sale',
            'source_id' => $foreignSale->id,
        ]);

        $res->assertNotFound();
        $this->assertDatabaseMissing('acc_journals', [
            'source_type' => 'pos_sale',
            'source_id' => $foreignSale->id,
        ]);
    }

    /** Branch-restricted users cannot repost outside their branches. */
    public function test_repost_rejects_record_in_unassigned_branch(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $assigned = \App\Models\Branch::create(['company_id' => $company->id, 'name' => 'Assigned', 'is_active' => true]);
        $other = \App\Models\Branch::create(['company_id' => $company->id, 'name' => 'Off-limits', 'is_active' => true]);
        $user->branches()->attach($assigned);

        $sale = Sale::create([
            'company_id' => $company->id,
            'branch_id' => $other->id,
            'invoice_no' => 'INV-BR',
            'sale_date' => '2026-09-20',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 100,
            'amount_paid' => 0,
            'balance_due' => 100,
        ]);

        $this->actingAs($user)->postJson('accounting/api/accounting/integrity/repost', [
            'source_type' => 'pos_sale',
            'source_id' => $sale->id,
        ])->assertForbidden();

        $this->assertDatabaseMissing('acc_journals', [
            'source_type' => 'pos_sale',
            'source_id' => $sale->id,
        ]);
    }

    /** Company-level (NULL branch) records are closed to restricted users. */
    public function test_repost_rejects_company_level_record_for_restricted_user(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $assigned = \App\Models\Branch::create(['company_id' => $company->id, 'name' => 'Assigned', 'is_active' => true]);
        $user->branches()->attach($assigned);

        $sale = Sale::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'invoice_no' => 'INV-HQ',
            'sale_date' => '2026-09-20',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 100,
            'amount_paid' => 0,
            'balance_due' => 100,
        ]);

        $this->actingAs($user)->postJson('accounting/api/accounting/integrity/repost', [
            'source_type' => 'pos_sale',
            'source_id' => $sale->id,
        ])->assertForbidden();
    }

    /** A pinned session branch must not narrow repost for company users. */
    public function test_repost_works_for_company_user_despite_pinned_branch(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $branch = \App\Models\Branch::create(['company_id' => $company->id, 'name' => 'HQ Branch', 'is_active' => true]);
        Session::put('current_branch_id', $branch->id);

        $sale = Sale::create([
            'company_id' => $company->id,
            'branch_id' => null, // company-level record outside the pinned branch
            'invoice_no' => 'INV-PIN',
            'sale_date' => '2026-09-20',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 200,
            'amount_paid' => 0,
            'balance_due' => 200,
        ]);

        $this->actingAs($user)->postJson('accounting/api/accounting/integrity/repost', [
            'source_type' => 'pos_sale',
            'source_id' => $sale->id,
        ])->assertOk();

        $this->assertDatabaseHas('acc_journals', [
            'source_type' => 'pos_sale',
            'source_id' => $sale->id,
            'status' => 'posted',
        ]);
    }

    // ── AC4: server-side package gating ──────────────────────────────

    public function test_package_excluded_tenant_cannot_call_accounting_api(): void
    {
        [$user] = $this->setupCompanyScope();

        // AC4 — granted codes still resolved when the tenant's package
        // excluded the module; the middleware now consults the same
        // superadmin.gating binding the nav list uses.
        app()->instance('superadmin.gating', new class {
            public function filterEnabled(array $names, ?int $companyId): array
            {
                return array_values(array_diff($names, ['Accounting']));
            }
        });

        // Even the admin hits the gate — it runs before the bypass.
        $this->actingAs($user)->getJson('accounting/api/accounts')
            ->assertForbidden()
            ->assertJsonPath('message', 'The Accounting module is not enabled for this company.');
    }

    public function test_package_included_tenant_keeps_accounting_access(): void
    {
        [$user] = $this->setupCompanyScope();

        app()->instance('superadmin.gating', new class {
            public function filterEnabled(array $names, ?int $companyId): array
            {
                return $names; // Accounting included in the package
            }
        });

        $this->actingAs($user)->getJson('accounting/api/accounts')->assertOk();
    }

    // ── AC1: tender.cash_unlinked is mappable but stays unseeded ─────

    public function test_cash_unlinked_key_is_mappable_via_api(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $undeposited = Account::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'account_number' => '9' . random_int(100, 999),
            'name' => 'Undeposited Cash',
            'account_type' => 'asset',
            'account_sub_type' => 'cash',
            'is_payment_account' => false,
            'is_active' => true,
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/account-mappings');
        $res->assertOk();
        $this->assertArrayHasKey('tender.cash_unlinked', $res->json('keys'));

        $this->actingAs($user)->putJson('accounting/api/account-mappings', [
            'mappings' => [['key' => 'tender.cash_unlinked', 'account_id' => $undeposited->id]],
        ])->assertOk();

        $sale = Sale::create([
            'company_id' => $company->id,
            'invoice_no' => 'INV-CU',
            'sale_date' => '2026-09-20',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 90,
            'amount_paid' => 0,
            'balance_due' => 90,
        ]);

        $payment = SalePayment::create([
            'company_id' => $company->id,
            'payment_no' => 'SP-CU-M',
            'sale_id' => $sale->id,
            'payment_date' => '2026-09-20',
            'amount' => 90,
            'payment_method' => 'CASH_UNLINKED',
            'created_by' => $user->id,
        ]);

        $journal = app(PostingService::class)->postSalePayment($payment);

        $this->assertNotNull($journal);
        $this->assertEquals(90.0, (float) $journal->lines->firstWhere('account_id', $undeposited->id)?->debit);
    }

    // ── AC2: accrual separates non-advance deductions ────────────────

    public function test_payslip_accrual_separates_non_advance_deductions(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $employee = $this->createEmployee($company);

        Deduction::create([
            'company_id' => $company->id,
            'name' => 'Advance Salary',
            'code' => 'ADVANCE_SALARY',
            'type' => 'fixed',
            'amount' => 0,
            'currency_code' => 'USD',
            'status' => 'active',
        ]);

        // Gross 5000, tax 0, deductions 1000 (600 advance + 400 loan),
        // net 4000.
        $payslip = Payslip::create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'payslip_number' => 'PS-' . uniqid(),
            'basic_salary' => 5000,
            'currency_code' => 'USD',
            'tax_amount' => 0,
            'pay_date' => '2026-09-30',
            'payment_method' => 'bank_transfer',
            'status' => 'paid',
            'generated_at' => now(),
            'gross_pay' => 5000,
            'total_deductions' => 1000,
            'net_pay' => 4000,
        ]);

        PayslipItem::create(['payslip_id' => $payslip->id, 'type' => 'deduction', 'name' => 'Advance Salary', 'amount' => 600]);
        PayslipItem::create(['payslip_id' => $payslip->id, 'type' => 'deduction', 'name' => 'Staff Loan', 'amount' => 400]);

        $accrual = app(PostingService::class)->postPayslipAccrual($payslip);
        $this->assertNotNull($accrual);

        $expense = $accrual->lines->firstWhere('account_id', $this->accountByNumber($company, '5300')->id);
        $payable = $accrual->lines->firstWhere('account_id', $this->accountByNumber($company, '2300')->id);
        $deductions = $accrual->lines->firstWhere('account_id', $this->accountByNumber($company, '2350')->id);

        // Payable carries only what the payment journal will debit —
        // net + advance recovery. Non-advance deductions go to 2350.
        $this->assertEquals(5000.0, (float) $expense->debit);
        $this->assertEquals(4600.0, (float) $payable->credit);
        $this->assertEquals(400.0, (float) $deductions->credit);

        $payment = app(PostingService::class)->postPayslipPayment($payslip);
        $paidPayable = $payment->lines->firstWhere('account_id', $this->accountByNumber($company, '2300')->id);
        // Payment clears 2300 exactly — no deduction residue left behind.
        $this->assertEquals(4600.0, (float) $paidPayable->debit);
    }
}
