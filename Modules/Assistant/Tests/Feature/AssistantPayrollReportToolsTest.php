<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\HRMbot\Department;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\PayrollPeriod;
use App\Models\HRMbot\Payslip;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantPayrollReportToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function member(Company $company, array $permCodes = []): User
    {
        $uniq = substr(md5(uniqid('', true)), 0, 8);
        $role = Role::create(['name' => 'Staff-' . $uniq, 'code' => 'staff-' . $uniq, 'status' => 'active', 'company_id' => $company->id]);
        foreach ($permCodes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        return $user;
    }

    private function employee(User $user, string $first, array $over = []): Employee
    {
        return Employee::create(array_merge([
            'employee_number' => 'E' . rand(10000, 99999),
            'first_name' => $first, 'last_name' => 'Test',
            'email' => strtolower($first) . rand(1000, 9999) . '@test.local',
            'job_title' => 'Tester', 'salary_1' => 5000, 'currency_1' => 'USD',
            'employment_type' => 'full_time',
            'user_id' => $user->id,
            'status' => 'active',
        ], $over));
    }

    private function payslip(Employee $emp, PayrollPeriod $period, array $over = []): Payslip
    {
        return Payslip::create(array_merge([
            'employee_id' => $emp->id,
            'payroll_period_id' => $period->id,
            'payslip_number' => 'PS-' . rand(10000, 99999),
            'basic_salary' => 5000, 'currency_code' => 'USD',
            'total_allowances' => 500, 'total_deductions' => 200,
            'gross_pay' => 5500, 'net_pay' => 5300,
            'pay_date' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
            'status' => 'paid',
        ], $over));
    }

    private function period(Company $company): PayrollPeriod
    {
        return PayrollPeriod::create([
            'company_id' => $company->id,
            'name' => 'Jan 2026',
            'start_date' => '2026-01-01', 'end_date' => '2026-01-31',
            'status' => 'open',
        ]);
    }

    // =====================================================================

    public function test_payslip_report_summary(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $emp = $this->employee($u, 'Alice');
        $period = $this->period($company);
        $this->payslip($emp, $period);
        // Drafts never count (different period — one slip per employee per period).
        $draftPeriod = PayrollPeriod::create([
            'company_id' => $company->id, 'name' => 'Feb 2026',
            'start_date' => '2026-02-01', 'end_date' => '2026-02-28', 'status' => 'open',
        ]);
        $this->payslip($emp, $draftPeriod, ['status' => 'draft', 'net_pay' => 9999]);

        $res = ToolCatalog::execute('payslip_report_summary', [], $actor);
        $out = json_encode($res);
        $this->assertStringContainsString('1 payslip', $res['summary']);
        $this->assertStringContainsString('1 employee', $res['summary']);
        $this->assertStringContainsString('5,300.00 USD', $out);
        $this->assertStringNotContainsString('9,999', $out); // draft excluded
        foreach (['net_pay', 'basic_salary', 'total_allowances', 'currency_code'] as $banned) {
            $this->assertStringNotContainsString($banned, $out, "leaked {$banned}");
        }
    }

    public function test_payslip_report_employees_and_top_earners(): void
    {
        [$actor, $company] = $this->context();
        $u1 = $this->member($company);
        $u2 = $this->member($company);
        $e1 = $this->employee($u1, 'Alice');
        $e2 = $this->employee($u2, 'Bob', ['salary_1' => 3000]);
        $period = $this->period($company);
        $this->payslip($e1, $period);
        $this->payslip($e2, $period, ['basic_salary' => 3000, 'net_pay' => 3300, 'gross_pay' => 3300]);

        $res = ToolCatalog::execute('payslip_report_employees', ['search' => 'Alice'], $actor);
        $out = json_encode($res);
        $this->assertStringContainsString('1 employee', $res['summary']);
        $this->assertStringContainsString('Alice Test', $out);
        $this->assertStringContainsString('Jan 2026', $out); // period name
        foreach (['net_pay', 'payslip_count', 'currency1', 'payroll_periods'] as $banned) {
            $this->assertStringNotContainsString($banned, $out, "leaked {$banned}");
        }

        $top = ToolCatalog::execute('payslip_report_top_earners', [], $actor);
        $out = json_encode($top);
        $this->assertStringContainsString('Alice Test', $out);
        $this->assertStringContainsString('Bob Test', $out);
        $this->assertStringContainsString('5,300.00 USD', $out);
        $this->assertStringNotContainsString('net_pay', $out);
    }

    public function test_salary_distribution_summary_and_breakdown(): void
    {
        [$actor, $company] = $this->context();
        $dept = Department::create(['company_id' => $company->id, 'name' => 'Engineering', 'code' => 'ENG', 'status' => 'active']);
        $u1 = $this->member($company);
        $u2 = $this->member($company);
        $this->employee($u1, 'Alice', ['salary_1' => 6000, 'department_id' => $dept->id]);
        $this->employee($u2, 'Bob', ['salary_1' => 4000, 'department_id' => $dept->id, 'employment_type' => 'part_time']);

        $res = ToolCatalog::execute('salary_distribution_summary', [], $actor);
        $out = json_encode($res);
        $this->assertStringContainsString('2 active employee', $res['summary']);
        $this->assertStringContainsString('USD', $out);
        $this->assertStringContainsString('10,000.00', $out); // total payroll
        $this->assertStringContainsString('5,000.00', $out);  // average
        $this->assertStringContainsString('part-time', $out);
        $this->assertStringContainsString('full-time', $out);
        foreach (['salary_1', 'currency_1', 'total_payroll', 'avg_salary', 'min_salary', 'employment_type', 'full_time', 'part_time'] as $banned) {
            $this->assertStringNotContainsString($banned, $out, "leaked {$banned}");
        }

        $dept = ToolCatalog::execute('salary_distribution_breakdown', ['dimension' => 'department'], $actor);
        $out = json_encode($dept);
        $this->assertStringContainsString('Engineering', $out);
        $this->assertStringContainsString('slice', $dept['summary']);
        $this->assertStringNotContainsString('job_title', $out);

        $title = ToolCatalog::execute('salary_distribution_breakdown', ['dimension' => 'job title'], $actor);
        $this->assertStringContainsString('Tester', json_encode($title));

        $type = ToolCatalog::execute('salary_distribution_breakdown', ['dimension' => 'employment type'], $actor);
        $out = json_encode($type);
        $this->assertStringContainsString('full-time', $out);
        $this->assertStringContainsString('part-time', $out);
        $this->assertStringNotContainsString('full_time', $out);

        $bad = ToolCatalog::execute('salary_distribution_breakdown', ['dimension' => 'shoe size'], $actor);
        $this->assertStringContainsString('department, job title or employment type', $bad['summary']);
    }

    public function test_salary_distribution_employees_and_top_earners(): void
    {
        [$actor, $company] = $this->context();
        $u = $this->member($company);
        $this->employee($u, 'Alice', ['salary_1' => 6000, 'date_of_hire' => '2024-05-01']);

        $res = ToolCatalog::execute('salary_distribution_employees', ['search' => 'Alice'], $actor);
        $out = json_encode($res);
        $this->assertStringContainsString('1 employee', $res['summary']);
        $this->assertStringContainsString('Alice Test', $out);
        $this->assertStringContainsString('6,000.00 USD', $out);
        $this->assertStringContainsString('full-time', $out);
        foreach (['salary_1', 'currency_1', 'employee_number', 'employment_type', 'full_time'] as $banned) {
            $this->assertStringNotContainsString($banned, $out, "leaked {$banned}");
        }

        $top = ToolCatalog::execute('salary_distribution_top_earners', [], $actor);
        $out = json_encode($top);
        $this->assertStringContainsString('Alice Test', $out);
        $this->assertStringContainsString('6,000.00 USD', $out);
        foreach (['base_salary', 'total_allowances', 'total_compensation', 'salary_1'] as $banned) {
            $this->assertStringNotContainsString($banned, $out, "leaked {$banned}");
        }
    }

    public function test_permission_gates(): void
    {
        [$actor, $company] = $this->context();
        $member = $this->member($company);
        $viewer = $this->member($company, ['reports.payslips']);
        $distViewer = $this->member($company, ['reports.salary_distribution']);

        $memberTools = collect(ToolCatalog::forUser($member))->pluck('name');
        foreach (['payslip_report_summary', 'payslip_report_employees', 'payslip_report_top_earners',
                  'salary_distribution_summary', 'salary_distribution_breakdown', 'salary_distribution_employees', 'salary_distribution_top_earners'] as $t) {
            $this->assertNotContains($t, $memberTools, "{$t} leaked to member");
        }

        $viewerTools = collect(ToolCatalog::forUser($viewer))->pluck('name');
        $this->assertContains('payslip_report_summary', $viewerTools);
        $this->assertContains('payslip_report_employees', $viewerTools);
        $this->assertContains('payslip_report_top_earners', $viewerTools);
        $this->assertNotContains('salary_distribution_summary', $viewerTools); // different grant

        $distTools = collect(ToolCatalog::forUser($distViewer))->pluck('name');
        $this->assertContains('salary_distribution_summary', $distTools);
        $this->assertContains('salary_distribution_breakdown', $distTools);
        $this->assertNotContains('payslip_report_summary', $distTools);

        $denied = ToolCatalog::execute('payslip_report_summary', [], $member);
        $this->assertArrayHasKey('error', $denied);
    }
}
