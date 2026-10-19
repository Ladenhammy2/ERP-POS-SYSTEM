<?php

namespace Modules\SystemMonitor\Models;

use Illuminate\Database\Eloquent\Model;

class SystemMetric extends Model
{
    protected $table = 'sm_system_metrics';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'captured_at' => 'datetime',
    ];
}
