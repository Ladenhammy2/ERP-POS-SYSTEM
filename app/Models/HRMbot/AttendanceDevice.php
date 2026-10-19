<?php

namespace App\Models\HRMbot;

use App\Models\BelongsToCompany;


use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceDevice extends Model
{
    use HasFactory, BelongsToCompany;

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'device_type',
        'serial_number',
        'location_id',
        'api_key',
        'is_active',
        'last_seen_at',
    ];

    // The ingest credential is a shared secret — never serialize it. It is
    // revealed once at registration/regeneration via an explicit response
    // field; after that it lives only on the device and in this table.
    protected $hidden = [
        'api_key',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'last_seen_at' => 'datetime',
    ];

    public function location(): BelongsTo
    {
        return $this->belongsTo(AttendanceLocation::class);
    }
}