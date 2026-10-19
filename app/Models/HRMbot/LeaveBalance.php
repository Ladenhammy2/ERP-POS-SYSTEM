<?php

namespace App\Models\HRMbot;


use App\Models\HRMbot\Employee;
use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveBalance extends Model
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        // Same shared-row model as requests — a branch-less employee's
        // balance stays visible (and allocatable) to every branch.
        return true;
    }

    protected $fillable = [
        'employee_id',
        'leave_type_id',
        'company_id',
        'branch_id',
        'year',
        'allocated_days',
        'used_days',
        'carried_forward_days',
    ];

    protected $casts = [
        'year' => 'integer',
        'allocated_days' => 'decimal:1',
        'used_days' => 'decimal:1',
        'carried_forward_days' => 'decimal:1',
    ];

    protected $appends = [
        'remaining_days',
        'pending_days',
        'available_days',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function getRemainingDaysAttribute(): float
    {
        return (float) $this->allocated_days - (float) $this->used_days + (float) $this->carried_forward_days;
    }

    /**
     * Sum of total_days for all pending leave requests
     * for this employee/leave-type/year.
     */
    public function getPendingDaysAttribute(): float
    {
        if (array_key_exists('pending_days', $this->attributes)) {
            return (float) $this->attributes['pending_days'];
        }

        return (float) LeaveRequest::where('employee_id', $this->employee_id)
            ->where('leave_type_id', $this->leave_type_id)
            ->where('status', 'pending')
            ->whereYear('start_date', $this->year)
            ->sum('total_days');
    }

    /**
     * Remaining balance minus pending requests.
     * This is what the employee can actually still request.
     */
    public function getAvailableDaysAttribute(): float
    {
        return $this->remaining_days - $this->pending_days;
    }
}
