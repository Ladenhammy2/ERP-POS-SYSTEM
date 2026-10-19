<?php

namespace Tests\Feature\HRMbot;

use App\Models\Company;
use App\Models\Currency;
use App\Models\HRMbot\Allowance;
use App\Models\HRMbot\Deduction;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeAllowance;
use App\Models\HRMbot\EmployeeDeduction;
use App\Models\HRMbot\PayrollPeriod;
use App\Models\HRMbot\Payslip;
use App\Models\HRMbot\PayslipItem;
use App\Models\User;
use App\Services\HRMbot\PayslipSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class PayslipAutoSyncTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompanyScope(): array
    {
        // The currency catalog is global + seeded in real environments —
        // validators now exists-check codes, so tests need the row too.
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'is_active' => true]);

        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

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

    private function createPayrollPeriod(Company $company): PayrollPeriod
    {
        return PayrollPeriod::create([
            'company_id' => $company->id,
            'name' => 'August 2026',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
            'status' => 'active',
        ]);
    }

    private function createAllowance(Company $company, string $name = 'Transport', float $amount = 500): Allowance
    {
        return Allowance::create([
            'company_id' => $company->id,
            'name' => $name,
            'code' => 'ALW-' . uniqid(),
            'type' => 'fixed',
            'amount' => $amount,
            'currency_code' => 'USD',
            'calculation_base' => 'basic_salary',
            'is_recurring' => true,
            'is_taxable' => false,
            'status' => 'active',
        ]);
    }

    private function createDeduction(Company $company, string $name = 'Tax', float $amount = 300): Deduction
    {
        return Deduction::create([
            'company_id' => $company->id,
            'name' => $name,
            'code' => 'DED-' . uniqid(),
            'type' => 'fixed',
            'amount' => $amount,
            'currency_code' => 'USD',
            'calculation_base' => 'basic_salary',
            'is_recurring' => true,
            'is_pretax' => false,
            'status' => 'active',
        ]);
    }

    private function generatePayslip(Employee $employee, PayrollPeriod $period): Payslip
    {
        return Payslip::create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'payroll_period_id' => $period->id,
            'payslip_number' => 'PS-' . uniqid(),
            'basic_salary' => $employee->salary_1,
            'currency_code' => $employee->currency_1,
            'basic_salary_2' => 0,
            'currency_code_2' => null,
            'tax_amount' => 0,
            'tax_amount_2' => 0,
            'pay_date' => null,
            'payment_method' => 'bank_transfer',
            'status' => 'draft',
            'generated_at' => now(),
        ]);
    }

    public function test_adding_allowance_after_payslip_generation_syncs_draft_payslip(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $employee = $this->createEmployee($company);
        $period = $this->createPayrollPeriod($company);

        // Generate payslip with no allowances
        $payslip = $this->generatePayslip($employee, $period);
        $payslip->recalculate();

        $this->assertEquals(0, (float) $payslip->fresh()->total_allowances);
        $this->assertEquals(0, PayslipItem::where('payslip_id', $payslip->id)->count());

        // Add an allowance assignment after payslip was generated
        $allowance = $this->createAllowance($company, 'Transport', 500);
        $response = $this->actingAs($user)->post('/api/employee-allowances', [
            'employee_id' => $employee->id,
            'allowance_id' => $allowance->id,
            'currency_code' => 'USD',
        ]);

        $response->assertStatus(201);

        // Payslip should now have the allowance
        $payslip->refresh();
        $items = PayslipItem::where('payslip_id', $payslip->id)->get();
        $this->assertEquals(1, $items->count(), 'Payslip should have 1 item after adding allowance');
        $this->assertEquals('allowance', $items->first()->type);
        $this->assertEquals('Transport', $items->first()->name);
        $this->assertEqualsWithDelta(500, (float) $payslip->total_allowances, 0.01);
    }

    public function test_adding_deduction_after_payslip_generation_syncs_draft_payslip(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $employee = $this->createEmployee($company);
        $period = $this->createPayrollPeriod($company);

        $payslip = $this->generatePayslip($employee, $period);
        $payslip->recalculate();

        $this->assertEquals(0, (float) $payslip->fresh()->total_deductions);

        // Add a deduction assignment
        $deduction = $this->createDeduction($company, 'NSSF', 300);
        $response = $this->actingAs($user)->post('/api/employee-deductions', [
            'employee_id' => $employee->id,
            'deduction_id' => $deduction->id,
            'currency_code' => 'USD',
        ]);

        $response->assertStatus(201);

        $payslip->refresh();
        $items = PayslipItem::where('payslip_id', $payslip->id)->get();
        $this->assertEquals(1, $items->count());
        $this->assertEquals('deduction', $items->first()->type);
        $this->assertEquals('NSSF', $items->first()->name);
        $this->assertEqualsWithDelta(300, (float) $payslip->total_deductions, 0.01);
    }

    public function test_updating_allowance_amount_syncs_draft_payslip(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $employee = $this->createEmployee($company);
        $period = $this->createPayrollPeriod($company);
        $allowance = $this->createAllowance($company, 'Housing', 800);

        // Create allowance assignment before payslip generation
        $empAllowance = EmployeeAllowance::create([
            'employee_id' => $employee->id,
            'allowance_id' => $allowance->id,
            'company_id' => $company->id,
            'currency_code' => 'USD',
        ]);

        $payslip = $this->generatePayslip($employee, $period);
        app(PayslipSyncService::class)->syncForEmployee($employee->id);
        $payslip->refresh();

        $this->assertEqualsWithDelta(800, (float) $payslip->total_allowances, 0.01);

        // Update the allowance assignment amount
        $response = $this->actingAs($user)->put("/api/employee-allowances/{$empAllowance->id}", [
            'employee_id' => $employee->id,
            'allowance_id' => $allowance->id,
            'amount' => 1200,
            'currency_code' => 'USD',
        ]);

        $response->assertStatus(200);

        $payslip->refresh();
        $this->assertEqualsWithDelta(1200, (float) $payslip->total_allowances, 0.01, 'Payslip should reflect updated allowance amount');
    }

    public function test_deleting_allowance_syncs_draft_payslip(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $employee = $this->createEmployee($company);
        $period = $this->createPayrollPeriod($company);
        $allowance = $this->createAllowance($company, 'Meal', 250);

        $empAllowance = EmployeeAllowance::create([
            'employee_id' => $employee->id,
            'allowance_id' => $allowance->id,
            'company_id' => $company->id,
            'currency_code' => 'USD',
        ]);

        $payslip = $this->generatePayslip($employee, $period);
        app(PayslipSyncService::class)->syncForEmployee($employee->id);
        $payslip->refresh();

        $this->assertEquals(1, PayslipItem::where('payslip_id', $payslip->id)->count());

        // Delete the allowance assignment
        $response = $this->actingAs($user)->delete("/api/employee-allowances/{$empAllowance->id}");
        $response->assertStatus(200);

        $payslip->refresh();
        $this->assertEquals(0, PayslipItem::where('payslip_id', $payslip->id)->count(), 'Payslip items should be empty after deleting allowance');
        $this->assertEqualsWithDelta(0, (float) $payslip->total_allowances, 0.01);
    }

    public function test_approved_payslip_is_not_synced(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $employee = $this->createEmployee($company);
        $period = $this->createPayrollPeriod($company);

        $payslip = $this->generatePayslip($employee, $period);
        $payslip->update(['status' => 'approved']);
        $payslip->recalculate();

        $this->assertEquals(0, PayslipItem::where('payslip_id', $payslip->id)->count());

        // Add an allowance
        $allowance = $this->createAllowance($company, 'Bonus', 1000);
        $this->actingAs($user)->post('/api/employee-allowances', [
            'employee_id' => $employee->id,
            'allowance_id' => $allowance->id,
            'currency_code' => 'USD',
        ]);

        // Approved payslip should NOT be synced
        $payslip->refresh();
        $this->assertEquals(0, PayslipItem::where('payslip_id', $payslip->id)->count(), 'Approved payslip should not be synced');
        $this->assertEqualsWithDelta(0, (float) $payslip->total_allowances, 0.01);
    }

    public function test_sync_service_handles_multiple_allowances_and_deductions(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $employee = $this->createEmployee($company);
        $period = $this->createPayrollPeriod($company);

        // Create multiple allowances and deductions
        $allowance1 = $this->createAllowance($company, 'Transport', 500);
        $allowance2 = $this->createAllowance($company, 'Housing', 1000);
        $deduction1 = $this->createDeduction($company, 'NSSF', 200);
        $deduction2 = $this->createDeduction($company, 'PAYE', 800);

        EmployeeAllowance::create([
            'employee_id' => $employee->id, 'allowance_id' => $allowance1->id,
            'company_id' => $company->id, 'currency_code' => 'USD',
        ]);
        EmployeeAllowance::create([
            'employee_id' => $employee->id, 'allowance_id' => $allowance2->id,
            'company_id' => $company->id, 'currency_code' => 'USD',
        ]);
        EmployeeDeduction::create([
            'employee_id' => $employee->id, 'deduction_id' => $deduction1->id,
            'company_id' => $company->id, 'currency_code' => 'USD',
        ]);
        EmployeeDeduction::create([
            'employee_id' => $employee->id, 'deduction_id' => $deduction2->id,
            'company_id' => $company->id, 'currency_code' => 'USD',
        ]);

        $payslip = $this->generatePayslip($employee, $period);

        // Sync
        $synced = app(PayslipSyncService::class)->syncForEmployee($employee->id);
        $this->assertEquals(1, $synced);

        $payslip->refresh();
        $items = PayslipItem::where('payslip_id', $payslip->id)->get();
        $this->assertEquals(4, $items->count(), 'Should have 4 items (2 allowances + 2 deductions)');

        $this->assertEqualsWithDelta(1500, (float) $payslip->total_allowances, 0.01);
        $this->assertEqualsWithDelta(1000, (float) $payslip->total_deductions, 0.01);
        // gross = basic + allowances = 5000 + 1500 = 6500
        $this->assertEqualsWithDelta(6500, (float) $payslip->gross_pay, 0.01);
        // net = gross - deductions - tax = 6500 - 1000 - 0 = 5500
        $this->assertEqualsWithDelta(5500, (float) $payslip->net_pay, 0.01);
    }

    public function test_regenerate_endpoint_syncs_draft_payslips_for_period(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $employee = $this->createEmployee($company);
        $period = $this->createPayrollPeriod($company);

        // Generate a payslip with no allowances
        $payslip = $this->generatePayslip($employee, $period);
        $payslip->recalculate();

        $this->assertEquals(0, PayslipItem::where('payslip_id', $payslip->id)->count());

        // Add allowance and deduction directly (not via API, to test the endpoint itself)
        $allowance = $this->createAllowance($company, 'Transport', 600);
        $deduction = $this->createDeduction($company, 'Tax', 400);
        EmployeeAllowance::create([
            'employee_id' => $employee->id, 'allowance_id' => $allowance->id,
            'company_id' => $company->id, 'currency_code' => 'USD',
        ]);
        EmployeeDeduction::create([
            'employee_id' => $employee->id, 'deduction_id' => $deduction->id,
            'company_id' => $company->id, 'currency_code' => 'USD',
        ]);

        // Call the regenerate endpoint
        $response = $this->actingAs($user)->post('/api/payslips/regenerate', [
            'payroll_period_id' => $period->id,
        ]);

        $response->assertStatus(200);
        $this->assertEquals(1, $response->json('data.synced'));

        $payslip->refresh();
        $items = PayslipItem::where('payslip_id', $payslip->id)->get();
        $this->assertEquals(2, $items->count(), 'Should have 2 items after regenerate');
        $this->assertEqualsWithDelta(600, (float) $payslip->total_allowances, 0.01);
        $this->assertEqualsWithDelta(400, (float) $payslip->total_deductions, 0.01);
    }

    public function test_regenerate_endpoint_skips_approved_payslips(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $employee = $this->createEmployee($company);
        $period = $this->createPayrollPeriod($company);

        $payslip = $this->generatePayslip($employee, $period);
        $payslip->update(['status' => 'approved']);

        $allowance = $this->createAllowance($company, 'Bonus', 999);
        EmployeeAllowance::create([
            'employee_id' => $employee->id, 'allowance_id' => $allowance->id,
            'company_id' => $company->id, 'currency_code' => 'USD',
        ]);

        $response = $this->actingAs($user)->post('/api/payslips/regenerate', [
            'payroll_period_id' => $period->id,
        ]);

        $response->assertStatus(200);
        $this->assertEquals(0, $response->json('data.synced'), 'No approved payslips should be synced');

        $payslip->refresh();
        $this->assertEquals(0, PayslipItem::where('payslip_id', $payslip->id)->count());
    }
}
