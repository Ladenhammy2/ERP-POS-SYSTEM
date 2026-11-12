<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use App\Models\HRMbot\Employee;
use App\Models\User;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceTimesheet extends Model
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'employee_id',
        'period_start',
        'period_end',
        'total_worked_minutes',
        'total_overtime_minutes',
        'total_late_minutes',
        'total_early_leave_minutes',
        'days_present',
        'days_absent',
        'days_on_leave',
        'lock_status',
        'locked_by',
        'locked_at',
    ];

    protected $casts = [
        'period_start' => 'date:Y-m-d',
        'period_end' => 'date:Y-m-d',
        'locked_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function locker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }
}
