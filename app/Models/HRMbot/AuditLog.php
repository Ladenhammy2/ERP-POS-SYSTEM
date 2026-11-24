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

    /**
     * Credential material that must never sit in a viewable audit diff.
     * Call sites routinely dump full getAttributes() payloads — the User
     * audits alone were landing bcrypt hashes and live remember_tokens in
     * new_values, readable by every reports.audit_trail holder. Scrubbed
     * at write (the sealed chain only ever covers shareable data) and on
     * read (legacy rows stop leaking through the detail modal and
     * get_audit_entry). Exact keys are case-insensitive; suffixes catch
     * namespaced fields (smtp_password, unsubscribe_token) — deliberately
     * NO *_key suffix since dedupe_key/idempotency_key/storage_key are
     * business columns, not secrets.
     */
    private const SENSITIVE_KEYS = [
        'password', 'password_confirmation', 'current_password', 'new_password', 'old_password',
        'remember_token', 'token', 'api_token', 'access_token', 'refresh_token', 'id_token',
        'auth_token', 'session_token', 'csrf_token', 'bearer_token',
        'api_key', 'api_secret', 'client_secret', 'secret', 'private_key', 'shared_secret',
        'recovery_codes', 'otp', 'security_stamp',
        'pin', 'pin_hash', 'passcode', 'device_password',
        'credentials', 'authorization', 'session_id',
    ];

    private const SENSITIVE_SUFFIXES = [
        '_token', '_secret', '_password', '_passcode', '_pin', '_private_key',
        '_recovery_codes', '_otp',
    ];

    /**
     * Recursively replace credential-material values with a placeholder,
     * preserving keys and structure so the diff still reads as a diff.
     */
    public static function scrubSensitive(mixed $values): mixed
    {
        if (! is_array($values)) {
            return $values;
        }

        foreach ($values as $key => $value) {
            if ($value instanceof \Illuminate\Support\Collection) {
                $value = $value->all();
            }

            if (is_array($value)) {
                $values[$key] = self::scrubSensitive($value);
                continue;
            }

            if (! is_string($key)) {
                continue;
            }

            // Call sites that already mask ("[changed]") keep their marker.
            if (is_string($value) && preg_match('/^\[[a-z][a-z _-]*\]$/i', $value)) {
                continue;
            }

            $lower = strtolower($key);
            if (in_array($lower, self::SENSITIVE_KEYS, true)) {
                $values[$key] = '[redacted]';
                continue;
            }

            foreach (self::SENSITIVE_SUFFIXES as $suffix) {
                if (str_ends_with($lower, $suffix)) {
                    $values[$key] = '[redacted]';
                    break;
                }
            }
        }

        return $values;
    }

    /** Accept an array, Collection, or JSON string and return a scrubbed array/scalar. */
    private static function scrubInput(mixed $value): mixed
    {
        if ($value instanceof \Illuminate\Support\Collection) {
            $value = $value->all();
        }

        if (is_string($value) && $value !== '' && ($value[0] === '{' || $value[0] === '[')) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            }
        }

        return is_array($value) ? self::scrubSensitive($value) : $value;
    }

    public function setOldValuesAttribute(mixed $value): void
    {
        $this->attributes['old_values'] = $value === null ? null : $this->asJson(self::scrubInput($value));
    }

    public function setNewValuesAttribute(mixed $value): void
    {
        $this->attributes['new_values'] = $value === null ? null : $this->asJson(self::scrubInput($value));
    }

    // Read-side scrub: legacy rows written before the write-side mutator
    // still carry secrets on disk — never hand them to a serializer.
    public function getOldValuesAttribute(mixed $value): mixed
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? self::scrubSensitive($decoded) : $decoded;
    }

    public function getNewValuesAttribute(mixed $value): mixed
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? self::scrubSensitive($decoded) : $decoded;
    }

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

        // Raw attributes, not getAttribute(): the read-side accessors scrub
        // secrets for display, but the sealed hash must cover the exact
        // stored bytes — legacy rows were hashed over their unscrubbed
        // payloads and new rows over their scrubbed ones.
        $raw = $log->getAttributes();

        return implode('|', array_map(function ($f) use ($raw) {
            $v = $raw[$f] ?? null;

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
        // The chain is platform-wide, but a tenant viewer should not learn
        // other tenants' volumes or a foreign row's id — count the session
        // company's own rows alongside the global totals.
        $sessionCompany = \Session::get('current_company_id');
        $checkedInCompany = $sessionCompany ? 0 : null;
        $legacyInCompany = $sessionCompany ? 0 : null;

        foreach (static::withoutGlobalScopes()->orderBy('id')->cursor() as $row) {
            $mine = $checkedInCompany !== null && (int) $row->company_id === (int) $sessionCompany;

            if ($row->row_hash === null) {
                $legacy++;
                if ($mine) $legacyInCompany++;
                continue;
            }

            if ($row->prev_hash !== $expectedPrev
                || $row->row_hash !== hash('sha256', $row->prev_hash . '|' . self::canonicalPayload($row))) {
                return [
                    'checked' => $checked, 'legacy' => $legacy,
                    'checked_in_company' => $checkedInCompany, 'legacy_in_company' => $legacyInCompany,
                    'ok' => false, 'first_bad_id' => $row->id,
                    'first_bad_company_id' => $row->company_id,
                ];
            }

            $expectedPrev = $row->row_hash;
            $checked++;
            if ($mine) $checkedInCompany++;
        }

        return [
            'checked' => $checked, 'legacy' => $legacy,
            'checked_in_company' => $checkedInCompany, 'legacy_in_company' => $legacyInCompany,
            'ok' => true, 'first_bad_id' => null, 'first_bad_company_id' => null,
        ];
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
