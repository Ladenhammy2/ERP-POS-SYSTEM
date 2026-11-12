<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use App\Models\HRMbot\Employee;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceEvent extends Model
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    public const UPDATED_AT = null;

    /**
     * Every persisted punch is anomaly-checked — duplicate, impossible
     * travel, and geofence violations raise AttendanceException rows.
     * Inspection failures never block the punch itself.
     */
    protected static function booted(): void
    {
        static::created(function (AttendanceEvent $event) {
            try {
                app(\App\Services\Attendance\AnomalyDetector::class)->inspect($event);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'employee_id',
        'shift_instance_id',
        'event_type',
        'event_time',
        'timezone',
        'source',
        'device_id',
        'location_id',
        'latitude',
        'longitude',
        'verification_method',
        'ip_address',
    ];

    protected $casts = [
        'event_time' => 'datetime',
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function shiftInstance(): BelongsTo
    {
        return $this->belongsTo(ShiftInstance::class);
    }
}
