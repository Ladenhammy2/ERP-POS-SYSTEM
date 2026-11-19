<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use App\Models\HRMbot\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

class WeeklyPlan extends Model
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
        'created_by',
        'week_start_date',
        'week_end_date',
        'title',
        'status',
        'plan_submitted_at',
        'plan_approved_by',
        'plan_approved_at',
        'plan_rejection_reason',
        'execution_submitted_at',
        'execution_approved_by',
        'execution_approved_at',
        'execution_rejection_reason',
        'notes',
        'client_request_id',
        'is_late',
        'late_reason',
        'review_summary',
        'review_achievements',
        'review_challenges',
        'review_next_focus',
        'review_support_needed',
    ];

    protected $casts = [
        'week_start_date' => 'date:Y-m-d',
        'week_end_date' => 'date:Y-m-d',
        'plan_submitted_at' => 'datetime',
        'plan_approved_at' => 'datetime',
        'execution_submitted_at' => 'datetime',
        'execution_approved_at' => 'datetime',
        'is_late' => 'boolean',
    ];

    protected $appends = ['is_assigned'];

    public function getIsAssignedAttribute(): bool
    {
        return $this->created_by !== null && $this->created_by !== Auth::id();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function days(): HasMany
    {
        return $this->hasMany(WeeklyPlanDay::class)->orderBy('plan_date')->orderBy('sort_order');
    }

    public function changeLogs(): HasMany
    {
        return $this->hasMany(WeeklyPlanChangeLog::class)->orderBy('changed_at');
    }

    public function planApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'plan_approved_by');
    }

    public function executionApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'execution_approved_by');
    }
}
