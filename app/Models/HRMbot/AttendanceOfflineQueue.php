<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use App\Models\HRMbot\Employee;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceOfflineQueue extends Model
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
        'payload',
        'client_signature',
        'signature_verified',
        'client_timestamp',
        'sync_status',
        'synced_event_id',
        'rejection_reason',
    ];

    protected $casts = [
        'payload' => 'array',
        'client_timestamp' => 'datetime',
        'signature_verified' => 'boolean',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
