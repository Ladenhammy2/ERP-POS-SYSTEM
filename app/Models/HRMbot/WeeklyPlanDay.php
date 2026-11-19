<?php

namespace App\Models\HRMbot;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WeeklyPlanDay extends Model
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $fillable = [
        'weekly_plan_id',
        'company_id',
        'branch_id',
        'plan_date',
        'day_of_week',
        'sort_order',
        'planned_location',
        'planned_customer_id',
        'planned_area',
        'planned_priority',
        'planned_description',
        'planned_effort_minutes',
        'actual_location',
        'actual_customer_id',
        'actual_area',
        'actual_priority',
        'actual_description',
        'execution_notes',
        'execution_latitude',
        'execution_longitude',
        'progress_percent',
        'blocker',
        'carry_count',
        'carried_from_day_id',
        'disposition',
        'day_status',
        'day_submitted_at',
        'day_approved_by',
        'day_approved_at',
        'day_rejection_reason',
    ];

    protected $casts = [
        'plan_date' => 'date:Y-m-d',
        'day_of_week' => 'integer',
        'sort_order' => 'integer',
        'day_submitted_at' => 'datetime',
        'day_approved_at' => 'datetime',
        'execution_latitude' => 'decimal:7',
        'execution_longitude' => 'decimal:7',
        'planned_effort_minutes' => 'integer',
        'progress_percent' => 'integer',
        'carry_count' => 'integer',
    ];

    public function weeklyPlan(): BelongsTo
    {
        return $this->belongsTo(WeeklyPlan::class);
    }

    public function dayApprover(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'day_approved_by');
    }

    public function plannedCustomer(): BelongsTo
    {
        return $this->belongsTo(\App\Models\POSbot\Customer::class, 'planned_customer_id');
    }

    public function actualCustomer(): BelongsTo
    {
        return $this->belongsTo(\App\Models\POSbot\Customer::class, 'actual_customer_id');
    }

    public function changeLogs(): HasMany
    {
        return $this->hasMany(WeeklyPlanChangeLog::class)->orderBy('changed_at');
    }
}
