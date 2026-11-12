<?php

namespace Tests\Feature\HRMbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\AttendanceDevice;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\Holiday;
use App\Models\HRMbot\LeaveBalance;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\LeaveType;
use App\Models\HRMbot\PayrollPeriod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\Account;
use Tests\TestCase;

/**
 * H-series — HRM company/branch scoping.
 *
 *  H1  admin leave submit must not 500 (closure captures $employee)
 *  H2  payroll periods: restricted can't mint NULL (company-level)
 *      periods and can't write NULL-branch rows
 *  H3  payslip/advance payment_account_id must match the money's branch
 *  H4  company-level masters (leave types, holidays, devices, …) are
 *      unrestricted-write and stamp branch_id NULL
 *  H5  audit rows attribute the SUBJECT's branch, not the session's
 */
class HrmBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        return Company::create(['name' => 'HRM Co', 'is_active' => true, 'default_currency_code' => 'USD']);
    }

    private function makeBranch(Company $company, string $name): Branch
    {
        return Branch::create(['company_id' => $company->id, 'name' => $name, 'is_active' => true]);
    }

    /** role=admin clears permission middleware; branch rows = restricted slice. */
    private function makeUser(Company $company, array $branches = []): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        if ($branches) {
            $user->branches()->attach(collect($branches)->pluck('id'));
        }

        return $user;
    }

    private function makeEmployee(Company $company, ?int $branchId): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'employee_number' => 'E-' . uniqid(),
            'first_name' => 'Ann',
            'last_name' => 'Lee',
            'email' => 'ann.' . uniqid() . '@x.com',
            'job_title' => 'Clerk',
            'status' => 'active',
            'salary_1' => 1000,
            'currency_1' => 'USD',
        ]);
    }

    private function makeLeaveType(Company $company): LeaveType
    {
        return LeaveType::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'Annual',
            'code' => 'ANN' . random_int(100, 999),
            'default_days' => 20,
            'is_paid' => true,
            'status' => 'active',
        ]);
    }

    private function makeBalance(Employee $employee, LeaveType $type, int $year): LeaveBalance
    {
        // The employee observer may already have provisioned the year's
        // balance for active types — top it up rather than colliding.
        return LeaveBalance::withoutGlobalScopes()->updateOrCreate(
            [
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'year' => $year,
            ],
            [
                'company_id' => $employee->company_id,
                'branch_id' => $employee->branch_id,
                'allocated_days' => 20,
                'used_days' => 0,
                'carried_forward_days' => 0,
            ]
        );
    }

    private function asCompany(User $user, Company $company, ?int $sessionBranch = null): self
    {
        $session = ['current_company_id' => $company->id];
        if ($sessionBranch) {
            $session['current_branch_id'] = $sessionBranch;
        }

        return $this->actingAs($user)->withSession($session);
    }

    // ---------------- H1 + H5: admin leave submit ----------------

    public function test_admin_leave_store_works_and_attributes_subject_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $admin = $this->makeUser($company);
        $employee = $this->makeEmployee($company, $branchB->id);
        $type = $this->makeLeaveType($company);
        $this->makeBalance($employee, $type, now()->year);

        // Unpinned admin — the session carries NO branch, so a stamped
        // audit branch can only have come from the subject (H5).
        $response = $this->asCompany($admin, $company)
            ->postJson('/api/leave-requests', [
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'start_date' => now()->nextWeekday()->toDateString(),
                'end_date' => now()->nextWeekday()->toDateString(),
                'reason' => 'Test',
            ]);

        $response->assertCreated();

        $leave = LeaveRequest::withoutGlobalScopes()->latest('id')->first();
        $this->assertSame($branchB->id, $leave->branch_id);

        $audit = AuditLog::withoutGlobalScopes()
            ->where('subject_type', 'LeaveRequest')
            ->where('subject_id', $leave->id)
            ->latest('id')->first();
        $this->assertSame($branchB->id, $audit->branch_id);
    }

    // ---------------- H2: payroll-period branch contract ----------------

    public function test_restricted_unpinned_user_cannot_create_company_level_period(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $restricted = $this->makeUser($company, [$branchA, $branchB]);

        // No session pin → resolves to NULL = a company-level period
        // covering every branch — restricted users can't mint those.
        $this->asCompany($restricted, $company)
            ->postJson('/api/payroll-periods', [
                'name' => 'Sneaky Period',
                'start_date' => '2027-01-01',
                'end_date' => '2027-01-31',
                'status' => 'active',
            ])->assertUnprocessable()
            ->assertJsonPath('errors.branch_id.0', 'branch_required');

        $this->assertDatabaseMissing('payroll_periods', ['name' => 'Sneaky Period']);
    }

    public function test_restricted_user_cannot_write_company_level_period(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'A');
        $restricted = $this->makeUser($company, [$branch]);
        $period = PayrollPeriod::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'Company Wide',
            'start_date' => '2027-02-01',
            'end_date' => '2027-02-28',
            'status' => 'active',
        ]);

        $this->asCompany($restricted, $company, $branch->id)
            ->putJson("/api/payroll-periods/{$period->id}", [
                'name' => 'Hijacked',
                'start_date' => '2027-02-01',
                'end_date' => '2027-02-28',
                'status' => 'inactive',
            ])->assertForbidden();

        $this->asCompany($restricted, $company, $branch->id)
            ->deleteJson("/api/payroll-periods/{$period->id}")
            ->assertForbidden();

        $this->assertSame('Company Wide', $period->fresh()->name);
    }

    public function test_unrestricted_user_creates_company_level_and_branch_periods(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'A');
        $admin = $this->makeUser($company);

        // branch_id 0 = company-level — unrestricted only.
        $this->asCompany($admin, $company)
            ->postJson('/api/payroll-periods', [
                'name' => 'Company Period',
                'start_date' => '2027-03-01',
                'end_date' => '2027-03-31',
                'status' => 'active',
                'branch_id' => 0,
            ])->assertCreated();

        $this->assertNull(PayrollPeriod::withoutGlobalScopes()->where('name', 'Company Period')->value('branch_id'));
    }

    // ---------------- H3: payment account branch compat ----------------

    public function test_payslip_rejects_payment_account_at_another_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $admin = $this->makeUser($company);
        $employee = $this->makeEmployee($company, $branchA->id);
        $period = PayrollPeriod::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'Open Period',
            'start_date' => '2027-04-01',
            'end_date' => '2027-04-30',
            'status' => 'active',
        ]);

        $foreignAccount = Account::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchB->id,
            'account_number' => 'P' . random_int(10000, 99999),
            'name' => 'B Till',
            'account_type' => 'asset',
            'account_sub_type' => 'cash',
            'is_payment_account' => true,
            'is_active' => true,
        ]);

        $this->asCompany($admin, $company)
            ->postJson('/api/payslips', [
                'employee_id' => $employee->id,
                'payroll_period_id' => $period->id,
                'basic_salary' => 1000,
                'currency_code' => 'USD',
                'payment_method' => 'bank_transfer',
                'payment_account_id' => $foreignAccount->id,
            ])->assertUnprocessable()
            ->assertJsonValidationErrors('payment_account_id');
    }

    // ---------------- H4: company-level masters ----------------

    public function test_restricted_user_cannot_mutate_company_masters(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Only');
        $restricted = $this->makeUser($company, [$branch]);

        $this->asCompany($restricted, $company, $branch->id)
            ->postJson('/api/leave-types', [
                'name' => 'Sneaky Type', 'code' => 'SNK', 'status' => 'active',
            ])->assertForbidden();

        $this->asCompany($restricted, $company, $branch->id)
            ->postJson('/api/holidays', [
                'name' => 'Sneaky Holiday', 'holiday_date' => '2027-12-25',
            ])->assertForbidden();

        $this->asCompany($restricted, $company, $branch->id)
            ->postJson('/api/attendance/devices', [
                'name' => 'Sneaky Kiosk', 'device_type' => 'KIOSK',
            ])->assertForbidden();

        $this->asCompany($restricted, $company, $branch->id)
            ->postJson('/api/attendance/locations', [
                'name' => 'Sneaky Site', 'latitude' => 1, 'longitude' => 1,
            ])->assertForbidden();

        $this->asCompany($restricted, $company, $branch->id)
            ->postJson('/api/shift-definitions', [
                'name' => 'Sneaky Shift', 'start_time' => '09:00', 'end_time' => '17:00',
            ])->assertForbidden();

        $this->assertDatabaseMissing('leave_types', ['name' => 'Sneaky Type']);
        $this->assertDatabaseMissing('attendance_devices', ['name' => 'Sneaky Kiosk']);
    }

    public function test_unrestricted_user_creates_null_branch_masters(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeUser($company);

        // Pinned to a branch — the master is still company-level config
        // and must stamp NULL, not the session pin.
        $branch = $this->makeBranch($company, 'A');
        $this->asCompany($admin, $company, $branch->id)
            ->postJson('/api/holidays', [
                'name' => 'Founders Day', 'holiday_date' => '2027-07-04',
            ])->assertCreated();

        $holiday = Holiday::withoutGlobalScopes()->where('name', 'Founders Day')->first();
        $this->assertNull($holiday->branch_id);

        $device = AttendanceDevice::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'HQ Kiosk',
            'device_type' => 'KIOSK',
            'api_key' => \Illuminate\Support\Str::random(60),
            'is_active' => true,
        ]);
        $this->asCompany($admin, $company)
            ->deleteJson("/api/attendance/devices/{$device->id}")
            ->assertOk();
    }
}
