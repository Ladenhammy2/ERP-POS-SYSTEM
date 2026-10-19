<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $appends = ['name'];

    protected $fillable = [
        'employee_number',
        'first_name',
        'middle_name',
        'last_name',
        'profile_picture',
        'email',
        'phone',
        'gender',
        'date_of_birth',
        'national_id',
        'address',
        'emergency_contact_name',
        'emergency_contact_phone',
        'department_id',
        'job_title',
        'date_of_hire',
        'employment_type',
        'status',
        'salary_1',
        'currency_1',
        'salary_2',
        'currency_2',
        'bank_name',
        'bank_account',
        'tax_id',
        'company_id',
        'branch_id',
        'user_id',
        'client_request_id',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date:Y-m-d',
            'date_of_hire' => 'date:Y-m-d',
            'salary_1' => 'decimal:2',
            'salary_2' => 'decimal:2',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getNameAttribute(): string
    {
        return trim($this->first_name . ' ' . $this->middle_name . ' ' . $this->last_name);
    }

    public function employeeAllowances(): HasMany
    {
        return $this->hasMany(EmployeeAllowance::class);
    }

    public function allowances()
    {
        return $this->belongsToMany(Allowance::class, 'employee_allowance')
            ->withPivot(['id', 'amount', 'currency_code', 'start_date', 'end_date', 'recurrence_type', 'recurrence_months', 'notes'])
            ->using(EmployeeAllowance::class)
            ->withTimestamps();
    }

    public function employeeDeductions(): HasMany
    {
        return $this->hasMany(EmployeeDeduction::class);
    }

    public function deductions()
    {
        return $this->belongsToMany(Deduction::class, 'employee_deduction')
            ->withPivot(['id', 'amount', 'currency_code', 'start_date', 'end_date', 'notes'])
            ->using(EmployeeDeduction::class)
            ->withTimestamps();
    }

    public function leaveBalances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function weeklyPlans(): HasMany
    {
        return $this->hasMany(WeeklyPlan::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    public function employeeDocuments(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    public function attendanceEvents(): HasMany
    {
        return $this->hasMany(AttendanceEvent::class);
    }

    public function attendanceDaily(): HasMany
    {
        return $this->hasMany(AttendanceDaily::class);
    }

    public function shiftAssignments(): HasMany
    {
        return $this->hasMany(EmployeeShiftAssignment::class);
    }

    public function shiftInstances(): HasMany
    {
        return $this->hasMany(ShiftInstance::class);
    }

    public function attendanceExceptions(): HasMany
    {
        return $this->hasMany(AttendanceException::class);
    }

    public function attendanceCorrections(): HasMany
    {
        return $this->hasMany(AttendanceCorrection::class);
    }

    public function payslips(): HasMany
    {
        return $this->hasMany(Payslip::class);
    }
}
