<?php

namespace Modules\SystemMonitor\Models;

use Illuminate\Database\Eloquent\Model;

class UserPresence extends Model
{
    protected $table = 'sm_user_presence';

    protected $fillable = [
        'session_id', 'user_id', 'company_id', 'branch_id',
        'ip_address', 'user_agent', 'page', 'first_seen_at', 'last_seen_at',
    ];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(\App\Models\User::class);
    }

    /**
     * Liveness still lives on sessions.last_activity (every request
     * updates it); presence contributes the fields sessions lacks.
     */
    public static function upsertForSession(string $sessionId, array $attrs): ?self
    {
        if ($sessionId === '') {
            return null;
        }

        $row = static::firstOrNew(['session_id' => $sessionId]);
        $now = now();
        if (! $row->exists) {
            $row->first_seen_at = $now;
        }
        $row->fill($attrs);
        $row->last_seen_at = $now;

        try {
            $row->save();
        } catch (\Illuminate\Database\QueryException $e) {
            // Two requests from the same session racing the first pulse:
            // the unique index on session_id loses one — refetch and update.
            $row = static::where('session_id', $sessionId)->firstOrFail();
            $row->fill($attrs);
            $row->last_seen_at = $now;
            $row->save();
        }

        return $row;
    }
}
