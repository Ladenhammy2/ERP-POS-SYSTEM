<?php

namespace Modules\Backup\Models;

use Illuminate\Database\Eloquent\Model;

class BackupRun extends Model
{
    protected $table = 'backup_runs';

    protected $fillable = [
        'filename', 'kind', 'size_bytes', 'sha256', 'encrypted', 'uploaded_at',
        'duration_ms', 'status', 'error', 'triggered_by',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
        'duration_ms' => 'integer',
        'encrypted' => 'boolean',
        'uploaded_at' => 'datetime',
    ];
}
