<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;

/**
 * Orphan reaper for the private upload disk — the Phase-6 counterpart of
 * uploads:reconcile-storage. Reconcile keeps the ledger↔counter pair
 * honest; gc deals with files the ledger never saw:
 *
 *   - A disk file REFERENCED by an owning row but missing its ledger row
 *     (pre-ledger era upload) is LIVE, not garbage — gc backfills its
 *     `storage_files` row + counter credit so the accounting is whole.
 *   - A disk file referenced by NOTHING is an orphan — deleted with
 *     --apply once it's older than --days. A ledgered orphan goes through
 *     StorageUsage::release so its counter credit is returned and the
 *     row dropped — dropped references (proposal attachments, replaced
 *     files) would otherwise pin bytes against the cap forever.
 *   - The age floor is load-bearing: a file stored inside an uncommitted
 *     transaction has no visible ledger row yet, so only a file that has
 *     SAT for days can be reaped.
 *
 *   uploads:gc                      — dry-run report (default)
 *   uploads:gc --apply              — backfill live files + delete orphans
 *   uploads:gc --days=30            — age floor for deletion (default 7)
 *   uploads:gc --no-backfill        — skip crediting live-referenced files
 */
class UploadsGcCommand extends Command
{
    protected $signature = 'uploads:gc
                            {--apply : Perform backfills + deletions (default is a dry-run report)}
                            {--days=7 : Only reap orphans older than this many days}
                            {--no-backfill : Skip ledger backfill for live-referenced files}';

    protected $description = 'Reap unreferenced private-disk uploads and backfill ledger rows for live pre-ledger files';

    /** Platform assets on the private disk that are not uploads. */
    private const NOT_UPLOADS = ['firebase-service-account.json'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $days = max(0, (int) $this->option('days'));
        $backfill = $apply && ! $this->option('no-backfill');
        $cutoff = now()->subDays($days)->getTimestamp();

        if (! $apply) {
            $this->warn('DRY RUN — pass --apply to backfill ledger rows and delete orphans.');
        }

        $referenced = $this->referencedPaths();
        $ledgered = DB::table('storage_files')->where('disk', 'local')->pluck('path')->flip();

        $backfilled = $reaped = $kept = 0;
        $reapedBytes = $backfilledBytes = 0;
        $young = [];

        foreach (Storage::disk('local')->allFiles() as $path) {
            if (in_array($path, self::NOT_UPLOADS, true)) {
                continue;
            }

            $isLedgered = isset($ledgered[$path]);

            if (array_key_exists($path, $referenced)) {
                if ($isLedgered) {
                    continue; // live and already accounted
                }
                $bytes = (int) Storage::disk('local')->size($path);
                $backfilled++;
                $backfilledBytes += $bytes;
                if ($backfill) {
                    \App\Support\StorageUsage::creditStored(
                        $referenced[$path], 'local', $path, $bytes);
                }
                $this->line("  live  : {$path} (referenced, " . ($apply ? 'ledgered' : 'would be ledgered') . ')');
                continue;
            }

            $mtime = (int) Storage::disk('local')->lastModified($path);
            if ($mtime > $cutoff) {
                $kept++;
                if (count($young) < 20) {
                    $young[] = $path;
                }
                continue;
            }

            $reaped++;
            $reapedBytes += (int) Storage::disk('local')->size($path);
            $this->line("  orphan: {$path} (" . ($apply ? ($isLedgered ? 'released' : 'deleted') : 'would delete') . ')');
            if ($apply) {
                if ($isLedgered) {
                    // release() derives the owner from the ledger row —
                    // counter debit + row drop + file delete in one call.
                    \App\Support\StorageUsage::release('local', $path);
                } else {
                    Storage::disk('local')->delete($path);
                }
            }
        }

        $this->newLine();
        $this->info(($apply ? 'APPLIED' : 'PLAN')
            . " — {$backfilled} live file(s) " . ($apply ? 'ledgered' : 'to ledger') . " ({$backfilledBytes} B)"
            . ", {$reaped} orphan(s) " . ($apply ? 'deleted' : 'to delete') . " ({$reapedBytes} B)"
            . ", {$kept} orphan(s) kept (younger than {$days}d)");

        foreach ($young as $p) {
            $this->line("  kept  : {$p}");
        }

        return self::SUCCESS;
    }

    /**
     * Every private-disk path an owning row can still resolve to —
     * [normalizedKey => companyId]. Stored shapes vary (raw keys, legacy
     * /storage/ paths, full URLs) so each column gets the normalization
     * its own readers use.
     */
    private function referencedPaths(): array
    {
        $refs = [];

        // products.image — URL or raw key, only product-images tails count.
        foreach (DB::table('products')->whereNotNull('image')->cursor(['id', 'image', 'company_id']) as $r) {
            $file = $this->productImageFile($r->image);
            if ($file !== null) {
                $refs['product-images/' . $file] = (int) $r->company_id;
            }
        }

        // companies branding — CompanyBranding::key handles URL/storage/raw.
        foreach (DB::table('companies')->cursor(['id', 'logo_path', 'letterhead_path']) as $r) {
            foreach (['logo_path' => 'logos', 'letterhead_path' => 'letterheads'] as $col => $dir) {
                $key = \App\Support\CompanyBranding::key($r->$col, $dir);
                if ($key !== null) {
                    $refs[$key] = (int) $r->id;
                }
            }
        }

        // employees.profile_picture — 'employee-photos/x' (new) or
        // 'employees/x'/'storage/employees/x' (legacy).
        foreach (DB::table('employees')->whereNotNull('profile_picture')->cursor(['id', 'profile_picture', 'company_id']) as $r) {
            $path = (string) (parse_url($r->profile_picture, PHP_URL_PATH) ?: $r->profile_picture);
            $path = preg_replace('#^/?(api/media/|storage/)#', '', ltrim($path, '/'));
            if (preg_match('#^(employee-photos|employees)/([^/]+)$#', $path)) {
                $refs[$path] = (int) $r->company_id;
            }
        }

        // Verbatim-key columns — the stored value IS the private key.
        foreach ($this->verbatimColumns() as [$table, $column]) {
            if (! Schema::hasTable($table)) {
                continue; // absent module tables (Crm/Superadmin off)
            }
            foreach (DB::table($table)->whereNotNull($column)->cursor(['id', $column, 'company_id']) as $r) {
                $key = trim((string) $r->$column);
                if ($key !== '') {
                    $refs[$key] = (int) $r->company_id;
                }
            }
        }

        // expense_attachments owns no company column — the parent expense does.
        foreach (DB::table('expense_attachments')
                ->join('expenses', 'expenses.id', '=', 'expense_attachments.expense_id')
                ->whereNotNull('expense_attachments.file_path')
                ->cursor(['expense_attachments.file_path', 'expenses.company_id']) as $r) {
            $key = trim((string) $r->file_path);
            if ($key !== '') {
                $refs[$key] = (int) $r->company_id;
            }
        }

        // CRM attachments JSON — each element normalizes via its own rule.
        foreach (['crm_proposals', 'crm_proposal_templates'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->whereNotNull('attachments')->cursor(['id', 'attachments', 'company_id']) as $r) {
                foreach ((array) json_decode((string) $r->attachments, true) as $el) {
                    $key = \Modules\Crm\Support\ProposalAttachment::normalize(
                        is_string($el) ? $el : null);
                    if ($key !== null) {
                        $refs[$key] = (int) $r->company_id;
                    }
                }
            }
        }

        return $refs;
    }

    /** Columns whose stored value is already the canonical private key —
     *  every one of these tables carries its own company_id. */
    private function verbatimColumns(): array
    {
        return [
            // [table, column]
            ['document_versions', 'storage_key'],
            ['activity_media', 'file_url'],
            ['assets', 'image'],
            ['asset_maintenances', 'attachment'],
            ['sa_payments', 'proof_path'],
        ];
    }

    /**
     * Mirror of MigratePublicUploadsCommand::productImageFile — accept any
     * stored shape whose path tail is product-images/{file}.
     */
    private function productImageFile(?string $image): ?string
    {
        if (! $image) {
            return null;
        }
        $path = preg_replace('#^api/media/#', '', (string) (parse_url($image, PHP_URL_PATH) ?: $image));
        return preg_match('#(?:^|/)product-images/([^/]+)$#', $path, $m) ? $m[1] : null;
    }
}
