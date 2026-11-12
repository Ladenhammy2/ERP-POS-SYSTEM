<?php

namespace App\Models\HRMbot;

use App\Models\BelongsToCompany;


use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ShiftDefinition extends Model
{
    use HasFactory, BelongsToCompany, SoftDeletes;

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'start_time',
        'end_time',
        'crosses_midnight',
        'grace_minutes',
        'break_duration_minutes',
        'is_active',
    ];

    protected $casts = [
        'crosses_midnight' => 'boolean',
        'is_active' => 'boolean',
        'grace_minutes' => 'integer',
        'break_duration_minutes' => 'integer',
    ];

    public function employeeAssignments(): HasMany
    {
        return $this->hasMany(EmployeeShiftAssignment::class);
    }

    public function shiftInstances(): HasMany
    {
        return $this->hasMany(ShiftInstance::class);
    }
}