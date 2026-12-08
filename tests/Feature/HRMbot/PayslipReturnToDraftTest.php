<?php

namespace Tests\Feature\HRMbot;

use App\Models\Company;
use App\Models\Currency;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\PayrollPeriod;
use App\Models\HRMbot\Payslip;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Tests\TestCase;

/**
 * approved → draft payslip transition: the posted accrual journal is
 * voided via a mirror reversal (audit trail intact, balances unwind),
 * the approval-stamped fx_rate is cleared, and re-approval posts a
 * fresh accrual — never a duplicate.
 */
class PayslipReturnToDraftTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'is_active' => true]);
        $this->company = Company::create([
            'name' => 'Payroll Co',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        Session::put('current_company_id', $this->company->id);
        AccountingSeeder::seedForCompany($this->company->id);
    }

    private function makeUser(array $permissions): User
    {
        $role = Role::create([
            'company_id' => $this->company->id,
            'name' => 'Role ' . uniqid(),
            'code' => 'role-' . uniqid(),
            'status' => 'active',
        ]);
        foreach ($permissions as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($this->company);

        return $user;
    }

    private function makePayslip(?int $creatorId, string $status = 'draft'): Payslip
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'employee_number' => 'EMP-' . uniqid(),
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane.' . uniqid() . '@test.com',
            'job_title' => 'Staff',
            'status' => 'active',
            'salary_1' => 1000,
            'currency_1' => 'USD',
        ]);
        $period = PayrollPeriod::create([
            'company_id' => $this->company->id,
            'name' => 'Dec 2026',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'status' => 'active',
        ]);

        return Payslip::create([
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'payroll_period_id' => $period->id,
            'payslip_number' => 'PAY-' . uniqid(),
            'basic_salary' => 1000,
            'currency_code' => 'USD',
            'basic_salary_2' => 0,
            'currency_code_2' => null,
            'tax_amount' => 0,
            'tax_amount_2' => 0,
            'total_allowances' => 0,
            'total_allowances_2' => 0,
            'total_deductions' => 0,
            'total_deductions_2' => 0,
            'gross_pay' => 1000,
            'gross_pay_2' => 0,
            'net_pay' => 1000,
            'net_pay_2' => 0,
            'pay_date' => null,
            'payment_method' => 'cash',
            'status' => $status,
            'generated_at' => now(),
            'created_by' => $creatorId,
        ]);
    }

    public function test_approved_payslip_returns_to_draft_and_voids_accrual(): void
    {
        $creator = $this->makeUser(['payslip.create']);
        $approver = $this->makeUser(['payslip.approve']);
        $payslip = $this->makePayslip($creator->id);
        $payable = Account::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('account_number', '2300')
            ->first();

        $this->actingAs($approver)->postJson("/api/payslips/{$payslip->id}/approve")
            ->assertOk();

        $this->assertSame('approved', $payslip->fresh()->status);
        $accrual = Journal::withoutGlobalScopes()
            ->where('source_type', 'payslip_accrual')
            ->where('source_id', $payslip->id)
            ->first();
        $this->assertNotNull($accrual);
        $this->assertSame('posted', $accrual->status);
        $this->assertEquals(1000.0, (float) $payable->fresh()->current_balance);

        $this->actingAs($approver)->postJson("/api/payslips/{$payslip->id}/return-to-draft")
            ->assertOk();

        $payslip->refresh();
        $this->assertSame('draft', $payslip->status);
        $this->assertNull($payslip->fx_rate);

        // The accrual survives 'voided' + linked to a posted reversal —
        // the audit trail outlives the transition, balances unwind.
        $this->assertSame('voided', $accrual->fresh()->status);
        $reversal = Journal::withoutGlobalScopes()
            ->where('source_type', 'journal_reversal')
            ->where('source_id', $accrual->id)
            ->first();
        $this->assertNotNull($reversal);
        $this->assertSame('posted', $reversal->status);
        $this->assertEquals(0.0, (float) $payable->fresh()->current_balance);
    }

    public function test_reapproval_posts_a_fresh_accrual(): void
    {
        $approver = $this->makeUser(['payslip.approve']);
        $payslip = $this->makePayslip(null);

        $this->actingAs($approver)->postJson("/api/payslips/{$payslip->id}/approve")->assertOk();
        $this->actingAs($approver)->postJson("/api/payslips/{$payslip->id}/return-to-draft")->assertOk();
        $this->actingAs($approver)->postJson("/api/payslips/{$payslip->id}/approve")->assertOk();

        $posted = Journal::withoutGlobalScopes()
            ->where('source_type', 'payslip_accrual')
            ->where('source_id', $payslip->id)
            ->where('status', 'posted')
            ->get();
        $this->assertCount(1, $posted);

        $payable = Account::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('account_number', '2300')
            ->first();
        $this->assertEquals(1000.0, (float) $payable->fresh()->current_balance);
    }

    public function test_generator_cannot_return_own_payslip_to_draft(): void
    {
        $actor = $this->makeUser(['payslip.approve']);
        $payslip = $this->makePayslip($actor->id, 'approved');

        $this->actingAs($actor)->postJson("/api/payslips/{$payslip->id}/return-to-draft")
            ->assertStatus(422);

        $this->assertSame('approved', $payslip->fresh()->status);
    }

    public function test_only_approved_payslips_can_return_to_draft(): void
    {
        $actor = $this->makeUser(['payslip.approve']);
        $draft = $this->makePayslip(null, 'draft');
        $paid = $this->makePayslip(null, 'paid');
        $cancelled = $this->makePayslip(null, 'cancelled');

        $this->actingAs($actor)->postJson("/api/payslips/{$draft->id}/return-to-draft")
            ->assertStatus(403);
        $this->actingAs($actor)->postJson("/api/payslips/{$paid->id}/return-to-draft")
            ->assertStatus(403);
        $this->actingAs($actor)->postJson("/api/payslips/{$cancelled->id}/return-to-draft")
            ->assertStatus(403);
    }
}
