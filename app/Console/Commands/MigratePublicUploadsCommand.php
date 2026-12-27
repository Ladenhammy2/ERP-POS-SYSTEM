<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Storage-containment migration — pulls every upload that still sits in
 * a web-reachable location onto the private `local` disk and rewrites
 * the referencing columns to canonical `{dir}/{file}` keys.
 *
 *   php artisan uploads:migrate-public           (dry run — report only)
 *   php artisan uploads:migrate-public --apply   (move + rewrite)
 *
 * Buckets swept:
 *   public/product-images          → private/product-images   (products.image)
 *   public/logos                   → private/logos            (companies.logo_path)
 *   storage/app/public/logos       → private/logos
 *   public/letterheads             → private/letterheads      (companies.letterhead_path)
 *   storage/app/public/letterheads → private/letterheads
 *   storage/app/public/employees   → private/employees        (employees.profile_picture)
 *   storage/app/public/activity-media → private/activity-media (activity_media.file_url)
 *   storage/app/public/crm/proposal-attachments → private/... (same key —
 *                              ProposalAttachment::disk reads local first)
 *
 * Every move is copy→verify→delete-source; every column rewrite is
 * verified against the row's own normalized reference (a LIKE hit is
 * never trusted — `_`/`%` in names can't create a false match). Orphan
 * files (no DB reference) are still moved — containment beats tidiness;
 * the Phase-6 uploads:gc sweep reaps them.
 */
class MigratePublicUploadsCommand extends Command
{
    protected $signature = 'uploads:migrate-public {--apply : Perform the migration (default is a dry-run report)}';

    protected $description = 'Move uploads out of web-reachable locations onto the private disk and canonicalize stored keys.';

    private bool $apply = false;
    private int $moved = 0;
    private int $rewritten = 0;
    private int $skipped = 0;
    private array $problems = [];

    public function handle(): int
    {
        $this->apply = (bool) $this->option('apply');
        if (! $this->apply) {
            $this->warn('DRY RUN — pass --apply to perform changes.');
        }

        $this->bucket('product-images', public_path('product-images'), function (string $file) {
            // Rewrite referencing products to the canonical key.
            return DB::table('products')->where('image', 'like', '%' . $file)
                ->get(['id', 'image', 'company_id'])
                ->filter(fn ($r) => $this->productImageFile($r->image) === $file)
                ->map(fn ($r) => [$r->id, 'image', 'product-images/' . $file, $r->company_id]);
        });

        foreach (['logos' => 'logo_path', 'letterheads' => 'letterhead_path'] as $dir => $col) {
            foreach ([public_path($dir), storage_path('app/public/' . $dir)] as $source) {
                $this->bucket($dir, $source, function (string $file) use ($col, $dir) {
                    return DB::table('companies')
                        ->where($col, 'like', '%' . $dir . '%' . $file)
                        ->get(['id', $col])
                        ->filter(fn ($r) => \App\Support\CompanyBranding::key($r->$col, $dir) === $dir . '/' . $file)
                        ->map(fn ($r) => [$r->id, $col, $dir . '/' . $file, $r->id]);
                }, 'companies');
            }
        }

        // Employee photos — legacy `storage/employees/x` or `employees/x`
        // stored values canonicalize to `employees/x` on the private disk.
        $this->bucket('employees', storage_path('app/public/employees'), function (string $file) {
            return DB::table('employees')->where('profile_picture', 'like', '%' . $file)
                ->get(['id', 'profile_picture', 'company_id'])
                ->filter(fn ($r) => preg_replace('#^(/?storage/)#', '', (string) $r->profile_picture) === 'employees/' . $file)
                ->map(fn ($r) => [$r->id, 'profile_picture', 'employees/' . $file, $r->company_id]);
        }, 'employees');

        // Activity media — legacy `/storage/activity-media/x` values move
        // to the same `activity-media/{id}-{file}` shape localMediaKey
        // mints on read, keeping one naming convention.
        $this->bucket('activity-media', storage_path('app/public/activity-media'), function (string $file) {
            return DB::table('activity_media')->where('file_url', 'like', '%' . $file)
                ->get(['id', 'file_url', 'company_id'])
                ->filter(fn ($r) => basename(preg_replace('#^.*/storage/#', '', (string) $r->file_url)) === $file)
                ->map(fn ($r) => [$r->id, 'file_url', 'activity-media/' . $r->id . '-' . $file, $r->company_id]);
        }, 'activity_media', 'activity-media/{id}-{file}');

        // CRM proposal attachments — stored keys stay identical; the
        // readers resolve private-first already, so only bytes move.
        $crmDir = storage_path('app/public/crm/proposal-attachments');
        if (is_dir($crmDir)) {
            $this->moveFiles($crmDir, 'crm/proposal-attachments', null, null);
            // Two-level company-prefixed layout (crm/proposal-attachments/{co}/{file}).
            foreach (glob($crmDir . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
                if (preg_match('/^\d+$/', basename($sub))) {
                    $this->moveFiles($sub, 'crm/proposal-attachments/' . basename($sub), null, null);
                }
            }
        }

        // Anything left on the public disk that matches a known upload
        // bucket was handled above — surface what's left for review.
        $this->reportResidual();

        $this->newLine();
        $this->info(($this->apply ? 'APPLIED' : 'PLAN') . ": {$this->moved} file(s) moved, {$this->rewritten} column(s) rewritten, {$this->skipped} already-in-place.");
        foreach ($this->problems as $p) {
            $this->error('  ! ' . $p);
        }

        return $this->problems ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Move one source dir to a private-disk bucket, then rewrite every
     * referencing row via the resolver callback:
     *   fn(file) → Collection of [rowId, column, canonicalKey]
     */
    private function bucket(string $dir, string $sourceDir, callable $resolver, ?string $table = null, ?string $targetPattern = null): void
    {
        if (! is_dir($sourceDir)) {
            return;
        }
        $table ??= match ($dir) {
            'product-images' => 'products',
            'logos', 'letterheads' => 'companies',
            default => $dir,
        };

        foreach (scandir($sourceDir) ?: [] as $file) {
            if ($file === '.' || $file === '..' || ! is_file($sourceDir . '/' . $file)) {
                continue;
            }
            // Dotfiles are never upload artifacts — the per-dir .htaccess
            // shields in particular must stay put (a re-run used to eat them).
            if (str_starts_with($file, '.')) {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9._-]+$/', $file) !== 1) {
                $this->problems[] = "suspicious filename skipped: {$sourceDir}/{$file}";
                continue;
            }

            $rows = collect($resolver($file));
            if ($rows->isEmpty()) {
                $this->line("  orphan: {$dir}/{$file} (no referencing row — still moved)");
            }

            foreach ($rows as $row) {
                [$id, $column, $canonical] = $row;
                $companyId = $row[3] ?? null;
                $target = $targetPattern
                    ? str_replace('{id}', (string) $id, str_replace('{file}', $file, $targetPattern))
                    : $canonical;
                if ($this->moveOne($sourceDir . '/' . $file, $target)) {
                    $this->rewrite($table, (int) $id, $column, $canonical);
                    // Ledger the adopted file — reconcile counts it from
                    // day one instead of flagging it as an orphan.
                    if ($this->apply && Storage::disk('local')->exists($target)) {
                        \App\Support\StorageUsage::creditStored(
                            $companyId ? (int) $companyId : null,
                            'local', $target, (int) Storage::disk('local')->size($target));
                    }
                }
            }

            // Referenced rows are handled; if none matched, still move.
            if ($rows->isEmpty()) {
                $this->moveOne($sourceDir . '/' . $file, $dir . '/' . $file);
            } elseif (is_file($sourceDir . '/' . $file)) {
                // Every referencing row got its own copy+rewrite — the
                // source should be gone; if it isn't, rows shared one file.
                if (count($rows) > 1) {
                    @unlink($sourceDir . '/' . $file);
                }
            }
        }
    }

    private function moveFiles(string $sourceDir, string $targetDir, ?string $table, ?string $col): void
    {
        foreach (scandir($sourceDir) ?: [] as $file) {
            if ($file === '.' || $file === '..' || ! is_file($sourceDir . '/' . $file)
                || str_starts_with($file, '.')) {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9._-]+$/', $file) !== 1) {
                $this->problems[] = "suspicious filename skipped: {$sourceDir}/{$file}";
                continue;
            }
            $this->moveOne($sourceDir . '/' . $file, $targetDir . '/' . $file);
        }
    }

    /** Copy → verify → delete-source. Returns false when already in place. */
    private function moveOne(string $source, string $target): bool
    {
        $local = Storage::disk('local');
        if (! is_file($source)) {
            return false;
        }
        if ($local->exists($target) && hash_file('sha256', $source) === hash_file('sha256', $local->path($target))) {
            if ($this->apply) {
                @unlink($source);
            }
            $this->skipped++;
            return true;
        }
        if ($this->apply) {
            $local->put($target, file_get_contents($source));
            if (! $local->exists($target) || hash_file('sha256', $source) !== hash_file('sha256', $local->path($target))) {
                $this->problems[] = "copy-verify FAILED: {$source} → {$target}";
                return false;
            }
            @unlink($source);
        }
        $this->moved++;
        return true;
    }

    private function rewrite(string $table, int $id, string $column, string $value): void
    {
        if ($this->apply) {
            DB::table($table)->where('id', $id)->update([$column => $value]);
        }
        $this->rewritten++;
        $this->line("  {$table}.{$column} [id={$id}] → {$value}");
    }

    /** Mirror Product::localImageFilename's resolution without the file check —
     *  but accept ANY path tail of {anything}/product-images/{file}: the file
     *  physically sitting in this install's public dir is the ground truth,
     *  regardless of which host/base the stored URL was baked with. */
    private function productImageFile(?string $image): ?string
    {
        if (! $image) {
            return null;
        }
        $path = preg_replace('#^api/media/#', '', (string) (parse_url($image, PHP_URL_PATH) ?: $image));
        return preg_match('#(?:^|/)product-images/([^/]+)$#', $path, $m) ? $m[1] : null;
    }

    /**
     * After the sweep, flag DB references whose file exists nowhere —
     * they would 404 through the media gate.
     */
    private function reportResidual(): void
    {
        if (! $this->apply) {
            return;
        }
        foreach (DB::table('products')->whereNotNull('image')->get(['id', 'image']) as $row) {
            $file = $this->productImageFile($row->image);
            if ($file !== null && ! Storage::disk('local')->exists('product-images/' . $file)) {
                $this->problems[] = "products.id={$row->id} references missing file {$file}";
            }
        }
        foreach (['logo_path' => 'logos', 'letterhead_path' => 'letterheads'] as $col => $dir) {
            foreach (DB::table('companies')->whereNotNull($col)->get(['id', $col]) as $row) {
                $key = \App\Support\CompanyBranding::key($row->$col, $dir);
                if ($key !== null && ! Storage::disk('local')->exists($key)) {
                    $this->problems[] = "companies.{$col} id={$row->id} references missing {$key}";
                }
            }
        }
    }
}
