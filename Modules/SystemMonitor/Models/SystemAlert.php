<?php

namespace Modules\SystemMonitor\Models;

use Illuminate\Database\Eloquent\Model;

class SystemAlert extends Model
{
    protected $table = 'sm_system_alerts';

    public const STATUS_OPEN = 'open';
    public const STATUS_ACK = 'acknowledged';
    public const STATUS_RESOLVED = 'resolved';

    protected $fillable = [
        'company_id', 'rule', 'dedupe_key', 'severity', 'message', 'context',
        'status', 'triggered_at', 'acknowledged_by', 'acknowledged_at', 'resolved_at',
    ];

    protected $casts = [
        'context' => 'array',
        'triggered_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    /**
     * One OPEN row per (rule, company, dedupeKey): a repeat breach
     * refreshes triggered_at/context instead of stacking duplicate rows.
     * Condition alerts pass no key (one row per rule+company); event
     * alerts like new-device sign-ins key by subject, e.g. "u5:d<hash>".
     */
    public static function raise(string $rule, ?int $companyId, string $severity, string $message, array $context = [], ?string $dedupeKey = null): self
    {
        $open = static::where('rule', $rule)
            ->where('company_id', $companyId)
            ->where('dedupe_key', $dedupeKey)
            ->where('status', self::STATUS_OPEN)
            ->first();

        if ($open) {
            $open->update([
                'message' => $message,
                'context' => $context,
                'severity' => $severity,
                'triggered_at' => now(),
            ]);

            return $open;
        }

        return static::create([
            'company_id' => $companyId,
            'rule' => $rule,
            'dedupe_key' => $dedupeKey,
            'severity' => $severity,
            'message' => $message,
            'context' => $context,
            'status' => self::STATUS_OPEN,
            'triggered_at' => now(),
        ]);
    }

    /**
     * Auto-resolve an open alert once the breach clears (collector calls
     * this when a rule no longer matches). Only untyped condition alerts
     * clear — dedupe-keyed event alerts are resolved by a human.
     */
    public static function clear(string $rule, ?int $companyId): void
    {
        static::where('rule', $rule)
            ->where('company_id', $companyId)
            ->whereNull('dedupe_key')
            ->where('status', self::STATUS_OPEN)
            ->update(['status' => self::STATUS_RESOLVED, 'resolved_at' => now()]);
    }
}
