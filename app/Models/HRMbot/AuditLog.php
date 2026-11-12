<?php

namespace App\Models\HRMbot;

use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        // NULL-branch rows are company-level events (logins, console,
        // queue jobs) — an audit viewer restricted to branches must still
        // see them or whole event classes silently disappear.
        return true;
    }

    /**
     * Every AuditLog::create inside an impersonated session is tagged
     * with the real platform user — set centrally so the dozens of
     * call sites across core and modules need no changes. The session
     * key is written by the Superadmin module's impersonation flow;
     * when it's absent (normal sessions, console, queues, or the
     * module removed) this is an inert no-op.
     */
    /**
     * F15a — tamper-evident chain: every row's row_hash =
     * sha256(prev_hash || canonical payload), so deleting or editing an
     * audited event breaks every subsequent link. `audit:verify` walks the
     * chain and reports the first broken row.
     */
    protected static function booted(): void
    {
        static::creating(function (AuditLog $log) {
            if (! $log->impersonated_by && ($impersonator = \Session::get('impersonator_id'))) {
                $log->impersonated_by = $impersonator;
            }

            self::deriveSubjectBranch($log);
            self::stampChainHash($log);
        });
    }

    /**
     * Writes are wrapped in a transaction so the FOR UPDATE tail-lock in
     * stampChainHash() is held until the row commits — callers that already
     * wrap in DB::transaction get a savepoint, not a nested commit.
     */
    public function save(array $options = [])
    {
        return \Illuminate\Support\Facades\DB::transaction(fn () => parent::save($options));
    }

    /**
     * Attribute the row to the SUBJECT's branch, not the actor's session.
     * Call sites pass the audited record's attributes in new_values /
     * old_values — when they carry a branch_id it wins over the session
     * stamp the company hook applies (a manager pinned to branch A
     * approving branch B's request must log under B). An explicit
     * branch_id that differs from the session is kept as written.
     */
    private static function deriveSubjectBranch(AuditLog $log): void
    {
        $sessionBranch = \Session::get('current_branch_id');
        $explicit = $log->branch_id !== null
            && (int) $log->branch_id !== (int) $sessionBranch;
        if ($explicit) {
            return;
        }

        $subjectBranch = null;
        $found = false;
        foreach ([$log->new_values, $log->old_values] as $values) {
            if (is_array($values) && array_key_exists('branch_id', $values)) {
                $subjectBranch = $values['branch_id'];
                $found = true;
                break;
            }
        }

        // Subject attrs carry no branch → keep whatever the caller wrote
        // (explicit value or the session stamp) — never flatten to NULL.
        if (! $found) {
            return;
        }

        $log->branch_id = $subjectBranch === null || $subjectBranch === ''
            ? null
            : (int) $subjectBranch;
    }

    private static function stampChainHash(AuditLog $log): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('audit_logs', 'row_hash')) {
            return; // pre-migration / partial deploy safety
        }

        // Timestamps aren't set until after `creating` — pin them here so
        // the hash covers them and the stored values match what we hashed.
        $now = $log->freshTimestamp();
        $log->created_at ??= $now;
        $log->updated_at ??= $now;

        // The chain is global (not company-scoped) so cross-company trails
        // remain linked; a row deleted anywhere breaks the sequence.
        // FOR UPDATE under a transaction (see save()) makes InnoDB's
        // next-key lock serialize concurrent writers — without it two
        // simultaneous inserts could read the same tail and fork the chain.
        $prev = static::withoutGlobalScopes()->orderByDesc('id')->lockForUpdate()->value('row_hash')
            ?: str_repeat('0', 64);

        $log->prev_hash = $prev;
        $log->row_hash = hash('sha256', $prev . '|' . self::canonicalPayload($log));
    }

    /**
     * Deterministic serialization of the audited content. JSON columns are
     * arrays before insert but JSON strings when re-read — normalize both
     * through decode+encode so creation-time and verification-time hashes
     * agree byte-for-byte.
     */
    private static function canonicalPayload(AuditLog $log): string
    {
        $fields = [
            'company_id', 'branch_id', 'user_id', 'impersonated_by',
            'module', 'action', 'subject_type', 'subject_id', 'subject_name',
            'description', 'old_values', 'new_values',
            'ip_address', 'user_agent', 'created_at', 'updated_at',
        ];

        return implode('|', array_map(function ($f) use ($log) {
            $v = $log->getAttribute($f);

            if ($v instanceof \DateTimeInterface) {
                return $v->format('Y-m-d H:i:s');
            }

            if (is_array($v) || is_object($v)) {
                return json_encode(self::canonicalizeKeys((array) $v));
            }

            if (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) {
                $decoded = json_decode($v, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    return json_encode(self::canonicalizeKeys($decoded));
                }
            }

            return (string) $v;
        }, $fields));
    }

    /**
     * MySQL's JSON storage reorders object keys, so the same audit payload
     * can round-trip with different key order. ksort recursively gives both
     * the insert-time array and the re-read value one canonical encoding.
     */
    private static function canonicalizeKeys($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        // Preserve list order; only associative keys get sorted.
        if ($value !== [] && array_keys($value) === range(0, count($value) - 1)) {
            return array_map([self::class, 'canonicalizeKeys'], $value);
        }

        ksort($value);

        return array_map([self::class, 'canonicalizeKeys'], $value);
    }

    /**
     * Recompute the chain. Rows written before the chain existed carry no
     * hash and are reported as 'legacy'; the first hashed row is genesis.
     *
     * @return array{checked:int, legacy:int, ok:bool, first_bad_id:?int}
     */
    public static function verifyChain(): array
    {
        $expectedPrev = str_repeat('0', 64);
        $checked = 0;
        $legacy = 0;

        foreach (static::withoutGlobalScopes()->orderBy('id')->cursor() as $row) {
            if ($row->row_hash === null) {
                $legacy++;
                continue;
            }

            if ($row->prev_hash !== $expectedPrev
                || $row->row_hash !== hash('sha256', $row->prev_hash . '|' . self::canonicalPayload($row))) {
                return ['checked' => $checked, 'legacy' => $legacy, 'ok' => false, 'first_bad_id' => $row->id];
            }

            $expectedPrev = $row->row_hash;
            $checked++;
        }

        return ['checked' => $checked, 'legacy' => $legacy, 'ok' => true, 'first_bad_id' => null];
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'user_id',
        'impersonated_by',
        'module',
        'action',
        'subject_type',
        'subject_id',
        'subject_name',
        'description',
        'old_values',
        'new_values',
        'ip_address',
        'user_agent',
        'prev_hash',
        'row_hash',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function impersonator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'impersonated_by');
    }
}
