<?php

namespace Modules\SystemMonitor\Models;

use Illuminate\Database\Eloquent\Model;

class BlockedIp extends Model
{
    protected $table = 'sm_blocked_ips';

    protected $fillable = [
        'ip_address', 'company_id', 'reason', 'context', 'source',
        'created_by', 'expires_at', 'revoked_by', 'revoked_at',
    ];

    protected $casts = [
        'context' => 'array',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
