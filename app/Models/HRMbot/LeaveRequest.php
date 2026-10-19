<?php

namespace App\Models\HRMbot;


use App\Models\HRMbot\Employee;
use App\Models\User;
use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class LeaveRequest extends Model
{
    use HasFactory, BelongsToCompany, SoftDeletes;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        // Branch-less employees' requests land NULL — shared company-wide
        // so every branch-restricted approver can still see the queue.
        return true;
    }

    protected $fillable = [
        'employee_id',
        'leave_type_id',
        'company_id',
        'branch_id',
        'start_date',
        'end_date',
        'total_days',
        'day_part',
        'reason',
        'status',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'notes',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'total_days' => 'decimal:1',
        'approved_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
