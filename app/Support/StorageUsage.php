<?php

namespace App\Support;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Tenant storage accounting — the counter SecureUpload's quota check
 * reads and every file delete writes.
 *
 * Two tables back it:
 *  - `storage_files` ledger: one row per stored upload (company_id, disk,
 *    path, bytes). Inserted in the caller's transaction scope — a
 *    rolled-back write takes its ledger row with it.
 *  - `company_storage_usage`: the denormalized byte counter. credit() /
 *    debit() are atomic column math, safe under concurrent uploads.
 *
 * The package cap (`sa_packages.storage_limit_mb`) is read through the
 * `superadmin.gating` binding — absent module or NULL limit = uncapped.
 * `storage:reconcile` recomputes the counter from the ledger nightly.
 */
final class StorageUsage
{
    /** Bytes remaining under the company's package cap — NULL = uncapped. */
    public static function headroomBytes(?int $companyId): ?int
    {
        if (! $companyId) {
            return null;
        }

        $limit = self::limitBytes($companyId);
        if ($limit === null) {
            return null;
        }

        return $limit - self::usedBytes($companyId);
    }

    /**
     * 402 when `incoming` would push the company past its package storage
     * cap. Same contract as EnforceSubscription's package_limit_reached —
     * the SPA already knows how to surface it.
     */
    public static function assertWithinLimit(?int $companyId, int $incomingBytes): void
    {
        $headroom = self::headroomBytes($companyId);
        if ($headroom === null || $incomingBytes <= $headroom) {
            return;
        }

        $limitMb = (int) round((self::limitBytes($companyId) ?? 0) / 1048576);
        $usedMb = round(self::usedBytes($companyId) / 1048576, 1);

        throw new HttpResponseException(response()->json([
            'message' => __('Your storage limit of :limit MB is reached (:used MB used). Free up space or upgrade your subscription to continue.',
                ['limit' => $limitMb, 'used' => $usedMb]),
            'code' => 'package_limit_reached',
            'resource' => 'storage',
        ], 402));
    }

    /**
     * Ledger row + counter bump for a freshly stored file. Runs in the
     * caller's transaction scope — a rollback removes both writes.
     */
    public static function creditStored(?int $companyId, string $disk, string $path, int $bytes): void
    {
        $row = DB::table('storage_files')->where('disk', $disk)->where('path', $path)->first();

        if (! $row) {
            DB::table('storage_files')->insert([
                'company_id' => $companyId, 'disk' => $disk, 'path' => $path,
                'bytes' => $bytes, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($companyId) {
                self::credit($companyId, $bytes);
            }
            return;
        }

        // Existing ledger row — the counter moves only by the byte delta
        // so re-runs (migrate, adopt-on-read) stay idempotent.
        $delta = $bytes - (int) $row->bytes;
        DB::table('storage_files')->where('id', $row->id)
            ->update(['company_id' => $companyId, 'bytes' => $bytes, 'updated_at' => now()]);

        if ($delta !== 0) {
            $owner = $companyId ?? ($row->company_id ? (int) $row->company_id : null);
            if ($owner) {
                $delta > 0 ? self::credit($owner, $delta) : self::debit($owner, -$delta);
            }
        }
    }

    /**
     * Late-bind a ledger row to its tenant — registration stores the logo
     * before the company row exists, then assigns it inside the
     * provisioning transaction.
     */
    public static function assignCompany(string $disk, string $path, int $companyId): void
    {
        $row = DB::table('storage_files')->where('disk', $disk)->where('path', $path)->first();
        if (! $row) {
            return;
        }

        if ((int) $row->company_id === $companyId) {
            return;
        }

        DB::table('storage_files')->where('id', $row->id)->update(['company_id' => $companyId, 'updated_at' => now()]);
        if ($row->company_id) {
            self::debit((int) $row->company_id, (int) $row->bytes);
        }
        self::credit($companyId, (int) $row->bytes);
    }

    /**
     * Remove a stored file and everything it accounted for: file bytes,
     * ledger row, counter credit. Idempotent — a missing file or ledger
     * row just skips that step, so callers can run it on any stored value
     * (pre-ledger files debit by their measured size).
     */
    public static function release(string $disk, ?string $path, ?int $companyId = null): int
    {
        if (! $path) {
            return 0;
        }

        $row = DB::table('storage_files')->where('disk', $disk)->where('path', $path)->first();

        $bytes = $row ? (int) $row->bytes
            : (Storage::disk($disk)->exists($path) ? (int) Storage::disk($disk)->size($path) : 0);

        Storage::disk($disk)->delete($path);

        if ($row) {
            DB::table('storage_files')->where('id', $row->id)->delete();
        }

        $owner = $row?->company_id ? (int) $row->company_id : $companyId;
        if ($owner && $bytes > 0) {
            self::debit($owner, $bytes);
        }

        return $bytes;
    }

    public static function credit(int $companyId, int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }
        if (! self::bump($companyId, "used_bytes + {$bytes}")) {
            self::insertCounter($companyId, $bytes, "used_bytes + {$bytes}");
        }
    }

    public static function debit(int $companyId, int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }
        // Clamp at zero — a debit for a file the counter never saw
        // (pre-ledger era) must not drag the accounting negative.
        // CASE WHEN is the portable clamp: MySQL's GREATEST doesn't exist
        // on SQLite, which the test suite runs.
        $clamp = "CASE WHEN used_bytes >= {$bytes} THEN used_bytes - {$bytes} ELSE 0 END";
        if (! self::bump($companyId, $clamp)) {
            self::insertCounter($companyId, 0, $clamp);
        }
    }

    public static function usedBytes(int $companyId): int
    {
        return (int) (DB::table('company_storage_usage')->where('company_id', $companyId)->value('used_bytes') ?? 0);
    }

    /** Force-set a company's counter — storage:reconcile's write path. */
    public static function setUsedBytes(int $companyId, int $bytes): void
    {
        if (! self::bump($companyId, (string) max(0, $bytes))) {
            self::insertCounter($companyId, max(0, $bytes), (string) max(0, $bytes));
        }
    }

    /** Atomic column-math UPDATE — false when the counter row is absent. */
    private static function bump(int $companyId, string $expression): bool
    {
        return (bool) DB::table('company_storage_usage')
            ->where('company_id', $companyId)
            ->update(['used_bytes' => DB::raw($expression), 'updated_at' => now()]);
    }

    /** First-write insert; a concurrent writer's duplicate key retries the bump. */
    private static function insertCounter(int $companyId, int $initialBytes, string $retryExpression): void
    {
        try {
            DB::table('company_storage_usage')->insert([
                'company_id' => $companyId, 'used_bytes' => $initialBytes,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException) {
            self::bump($companyId, $retryExpression);
        }
    }

    /** Package cap in bytes — NULL = uncapped (no module, no subscription, no limit). */
    private static function limitBytes(int $companyId): ?int
    {
        if (! app()->bound('superadmin.gating')) {
            return null;
        }

        try {
            return app('superadmin.gating')->storageLimitBytes($companyId);
        } catch (\Throwable) {
            // Billing state must never break an upload — fail open like
            // the module-absent path; reconcile reports the drift.
            return null;
        }
    }
}
