<?php

namespace Modules\SystemMonitor\Models;

use Illuminate\Database\Eloquent\Model;

class KnownDevice extends Model
{
    protected $table = 'sm_known_devices';

    protected $fillable = [
        'user_id', 'company_id', 'ip_address', 'agent_hash', 'agent_label',
        'user_agent', 'first_seen_at', 'last_seen_at',
    ];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(\App\Models\User::class);
    }
}
