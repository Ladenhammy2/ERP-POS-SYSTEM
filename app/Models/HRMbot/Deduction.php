<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use App\Models\HRMbot\Employee;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Deduction extends Model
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

    public function employeeDeductions(): HasMany
    {
        return $this->hasMany(EmployeeDeduction::class);
    }

    public function employees()
    {
        return $this->belongsToMany(Employee::class, 'employee_deduction')
            ->withPivot(['id', 'amount', 'currency_code', 'start_date', 'end_date', 'notes'])
            ->using(EmployeeDeduction::class)
            ->withTimestamps();
    }
}
