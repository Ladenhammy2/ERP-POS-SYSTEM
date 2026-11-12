<?php

namespace App\Models\HRMbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\HRMbot\Employee;
use App\Models\BelongsToCompany;

class Allowance extends Model
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'code',
        'description',
        'type',
        'amount',
        'percentage',
        'currency_code',
        'calculation_base',
        'status',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'percentage' => 'decimal:2',
    ];

    public function employeeAllowances(): HasMany
    {
        return $this->hasMany(EmployeeAllowance::class);
    }

    public function employees()
    {
        return $this->belongsToMany(Employee::class, 'employee_allowance')
            ->withPivot(['id', 'amount', 'currency_code', 'start_date', 'end_date', 'recurrence_type', 'recurrence_months', 'notes'])
            ->using(EmployeeAllowance::class)
            ->withTimestamps();
    }
}
