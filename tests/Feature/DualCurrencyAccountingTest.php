<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\PayrollPeriod;
use App\Models\HRMbot\Payslip;
use App\Models\User;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\PostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class DualCurrencyAccountingTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompanyScope(): array
    {
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'is_active' => true]);
        Currency::firstOrCreate(['code' => 'SSP'], ['name' => 'South Sudanese Pound', 'is_active' => true]);

        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Dual Currency Co',
            'is_active' => true,
            'default_currency_code' => 'USD',
            'exchange_rates' => [
                'SSP' => [
                    'currency_code' => 'SSP',
                    'base_to_rate' => 2500,
                    'rate_to_base' => 0.0004,
                ],
            ],
        ]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        AccountingSeeder::seedForCompany($company->id);

        return [$user, $company];
    }

    public function test_company_exchange_rate_helper_converts_accurately(): void
    {
        [, $company] = $this->setupCompanyScope();

        $this->assertEquals(0.0004, $company->getExchangeRate('SSP'));
        $this->assertEquals(1.0, $company->getExchangeRate('USD'));

        // 250,000 SSP -> $100.00 USD
        $this->assertEquals(100.0, $company->convertCurrency(250000, 'SSP', 'USD'));

        // $100.00 USD -> 250,000 SSP
        $this->assertEquals(250000.0, $company->convertCurrency(100, 'USD', 'SSP'));
    }

    public function test_dual_currency_payslip_accrual_and_payment_postings(): void
    {
        [, $company] = $this->setupCompanyScope();

        $employee = Employee::create([
            'company_id' => $company->id,
            'employee_number' => 'EMP-001',
            'first_name' => 'Amina',
            'last_name' => 'Deng',
            'email' => 'amina.' . uniqid() . '@test.com',
            'job_title' => 'Pharmacist',
            'salary_1' => 400.00,
            'currency_1' => 'USD',
            'salary_2' => 200000.00,
            'currency_2' => 'SSP',
            'status' => 'active',
        ]);

        $period = PayrollPeriod::create([
            'company_id' => $company->id,
            'name' => 'November 2026',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => 'active',
        ]);

        // Dual accounts: Account 1 (USD Cash), Account 2 (SSP Cash)
        $usdAccount = Account::where('company_id', $company->id)
            ->where('account_number', '1010') // Cash on Hand
            ->first();

        $sspAccount = Account::create([
            'company_id' => $company->id,
            'account_number' => '1015',
            'name' => 'Cash on Hand (SSP)',
            'account_type' => 'asset',
            'account_sub_type' => 'cash',
            'is_payment_account' => true,
            'is_active' => true,
        ]);

        // Leg 1: $400 gross, $0 tax, $400 net (USD)
        // Leg 2: 200,000 SSP gross, 0 tax, 200,000 SSP net
        // At 0.0004 rate, 200,000 SSP = $80 USD
        // Total expense in base = $400 + $80 = $480 USD
        $payslip = Payslip::create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'payroll_period_id' => $period->id,
            'payslip_number' => 'PS-TEST-001',
            'basic_salary' => 400.00,
            'currency_code' => 'USD',
            'basic_salary_2' => 200000.00,
            'currency_code_2' => 'SSP',
            'gross_pay' => 400.00,
            'gross_pay_2' => 200000.00,
            'tax_amount' => 0.00,
            'tax_amount_2' => 0.00,
            'total_deductions' => 0.00,
            'total_deductions_2' => 0.00,
            'net_pay' => 400.00,
            'net_pay_2' => 200000.00,
            'status' => 'draft',
            'payment_method' => 'cash',
        ]);

        $posting = app(PostingService::class);

        // 1. Post Accrual
        $accrualJournal = $posting->postPayslipAccrual($payslip);
        $this->assertNotNull($accrualJournal);
        $this->assertEquals('payslip_accrual', $accrualJournal->source_type);

        $accrualJournal->load('lines.account');

        // Verify total debits = total credits = $480.00
        $expenseLine = $accrualJournal->lines->firstWhere('account.account_number', '5300'); // Payroll Expense
        $this->assertNotNull($expenseLine);
        $this->assertEquals(480.00, (float) $expenseLine->debit);

        $payableLine = $accrualJournal->lines->firstWhere('account.account_number', '2300'); // Payroll Payable
        $this->assertNotNull($payableLine);
        $this->assertEquals(480.00, (float) $payableLine->credit);

        // 2. Mark Paid with dual payment accounts
        $payslip->forceFill([
            'payment_account_id' => $usdAccount->id,
            'payment_account_id_2' => $sspAccount->id,
            'status' => 'paid',
        ])->save();

        $paymentJournal = $posting->postPayslipPayment($payslip->fresh());
        $this->assertNotNull($paymentJournal);
        $this->assertEquals('payslip_payment', $paymentJournal->source_type);

        $paymentJournal->load('lines.account');

        // Debit Payroll Payable: $480.00
        $debitPayable = $paymentJournal->lines->firstWhere('account.account_number', '2300');
        $this->assertNotNull($debitPayable);
        $this->assertEquals(480.00, (float) $debitPayable->debit);

        // Credit USD account: $400.00
        $creditUsd = $paymentJournal->lines->firstWhere('account_id', $usdAccount->id);
        $this->assertNotNull($creditUsd);
        $this->assertEquals(400.00, (float) $creditUsd->credit);

        // Credit SSP account: $80.00
        $creditSsp = $paymentJournal->lines->firstWhere('account_id', $sspAccount->id);
        $this->assertNotNull($creditSsp);
        $this->assertEquals(80.00, (float) $creditSsp->credit);
    }
}
