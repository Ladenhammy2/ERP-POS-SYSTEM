<?php

namespace App\Console\Commands;

use App\Support\StorageUsage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Nightly backstop for the storage-usage counter.
 *
 * The `storage_files` ledger is the source of truth: expected usage per
 * company = SUM(bytes) over rows whose file still exists. Stale ledger
 * rows (file deleted out-of-band) are dropped; the counter is then
 * rewritten to the computed truth. Files on the private disk with no
 * ledger row are reported as orphans — reaped by Phase-6 gc, not here.
 *
 *   uploads:reconcile-storage            — verify + repair counters
 *   uploads:reconcile-storage --check    — report drift only (exit 1 on drift)
 *   uploads:reconcile-storage --company=5
 */
class StorageReconcileCommand extends Command
{
    protected $signature = 'uploads:reconcile-storage
                            {--company= : Reconcile a single company id}
                            {--check : Report drift without writing — exits non-zero on drift}';

    protected $description = 'Recompute per-company storage usage from the file ledger and repair the counter';

    /** Files on the private disk that are platform assets, not uploads. */
    private const NOT_UPLOADS = ['firebase-service-account.json'];

    public function handle(): int
    {
        $check = (bool) $this->option('check');
        $companyFilter = $this->option('company') !== null ? (int) $this->option('company') : null;

        // 1 — drop ledger rows whose file is gone (out-of-band deletes).
        $stale = 0;
        DB::table('storage_files')->orderBy('id')->chunk(500, function ($rows) use (&$stale, $check) {
            foreach ($rows as $row) {
                if (! Storage::disk($row->disk)->exists($row->path)) {
                    $stale++;
                    if (! $check) {
                        DB::table('storage_files')->where('id', $row->id)->delete();
                    }
                }
            }
        });

        // 2 — expected usage per company = live ledger sum.
        $expected = DB::table('storage_files')
            ->select('company_id', DB::raw('SUM(bytes) AS total'))
            ->when($companyFilter, fn ($q) => $q->where('company_id', $companyFilter))
            ->groupBy('company_id')
            ->pluck('total', 'company_id');

        // Companies to reconcile: every company referenced by the ledger
        // or the counter — so a company whose files all vanished resets
        // to zero instead of keeping a phantom reading.
        $candidates = DB::table('company_storage_usage')
            ->when($companyFilter, fn ($q) => $q->where('company_id', $companyFilter))
            ->pluck('company_id')
            ->merge($expected->keys()->filter())
            ->unique();

        $drifted = 0;
        foreach ($candidates as $companyId) {
            $want = (int) ($expected[$companyId] ?? 0);
            $have = StorageUsage::usedBytes((int) $companyId);
            if ($want === $have) {
                continue;
            }
            $drifted++;
            $this->line("company {$companyId}: counter {$have} B → actual {$want} B (drift " . ($have - $want) . ' B)');
            if (! $check) {
                StorageUsage::setUsedBytes((int) $companyId, $want);
            }
        }

        // 3 — disk files with no ledger row = uploads the counter can
        // never see (pre-ledger era, manual copies). Report only.
        $ledgerPaths = DB::table('storage_files')->where('disk', 'local')->pluck('path')->flip();
        $orphans = collect(Storage::disk('local')->allFiles())
            ->reject(fn ($path) => isset($ledgerPaths[$path]) || in_array($path, self::NOT_UPLOADS, true))
            ->values();
        $orphanBytes = $orphans->sum(fn ($p) => (int) Storage::disk('local')->size($p));

        $this->info(($check ? 'CHECK' : 'RECONCILED')
            . " — {$drifted} counter(s) drifted" . ($check ? '' : ' and repaired')
            . ", {$stale} stale ledger row(s)" . ($check ? '' : ' dropped')
            . ", {$orphans->count()} orphan file(s) ({$orphanBytes} B) with no ledger row");

        if ($orphans->isNotEmpty() && $orphans->count() <= 50) {
            foreach ($orphans as $path) {
                $this->line("  orphan: {$path}");
            }
        }

        return $check && $drifted > 0 ? self::FAILURE : self::SUCCESS;
    }
}
