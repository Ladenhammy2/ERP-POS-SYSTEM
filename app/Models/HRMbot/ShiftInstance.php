<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use App\Models\HRMbot\Employee;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShiftInstance extends Model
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
        'shift_definition_id',
        'instance_date',
        'scheduled_start',
        'scheduled_end',
        'grace_deadline',
        'status',
    ];

    protected $casts = [
        'instance_date' => 'date:Y-m-d',
        'scheduled_start' => 'datetime',
        'scheduled_end' => 'datetime',
        'grace_deadline' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function shiftDefinition(): BelongsTo
    {
        return $this->belongsTo(ShiftDefinition::class)->withTrashed();
    }

    public function attendanceEvents(): HasMany
    {
        return $this->hasMany(AttendanceEvent::class);
    }

    public function attendanceDaily(): HasMany
    {
        return $this->hasMany(AttendanceDaily::class);
    }
}
