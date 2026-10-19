<?php

namespace App\Models\HRMbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use App\Models\BelongsToCompany;
use App\Models\HRMbot\Employee;

class EmployeeAllowance extends Pivot
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'employee_allowance';

    protected $fillable = [
        'employee_id',
        'allowance_id',
        'company_id',
        'branch_id',
        'amount',
        'currency_code',
        'start_date',
        'end_date',
        'recurrence_type',
        'recurrence_months',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    public $incrementing = true;

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function allowance(): BelongsTo
    {
        return $this->belongsTo(Allowance::class);
    }
}
