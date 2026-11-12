<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use App\Models\HRMbot\Employee;
use App\Models\User;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceCorrection extends Model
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
        'attendance_daily_id',
        'exception_id',
        'correction_type',
        'target_date',
        'requested_event_type',
        'requested_time',
        'requested_status',
        'reason',
        'status',
        'approved_by',
        'approved_at',
        'rejection_reason',
    ];

    protected $casts = [
        'target_date' => 'date:Y-m-d',
        'requested_time' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function attendanceDaily(): BelongsTo
    {
        return $this->belongsTo(AttendanceDaily::class);
    }

    public function exception(): BelongsTo
    {
        return $this->belongsTo(AttendanceException::class, 'exception_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
