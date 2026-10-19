<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveType extends Model
{
    use HasFactory, BelongsToCompany;

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'code',
        'description',
        'default_days',
        'is_paid',
        'is_carry_forward',
        'status',
    ];

    protected $casts = [
        'default_days' => 'decimal:1',
        'is_paid' => 'boolean',
        'is_carry_forward' => 'boolean',
    ];

    public function leaveBalances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }
}
