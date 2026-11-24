<?php

namespace Modules\Backup\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Modules\Backup\Mail\BackupAlertMail;
use Modules\Backup\Models\BackupRun;
use Modules\Backup\Models\BackupSetting;
use Modules\Backup\Support\BackupCrypto;
use Symfony\Component\Process\Process;

/**
 * Database snapshots via mysqldump → gzipped files under storage/app/backups.
 *
 * Real-time capture is NOT this service's job — MariaDB binary logging covers
 * per-operation capture; this produces point-in-time base snapshots that the
 * binlog can then be replayed on top of.
 */
class BackupService
{
    // *.sql, *.sql.gz, *.sql.gz.enc (db dumps) + *.zip, *.zip.enc (file uploads)
    public const FILENAME_PATTERN = '/^[A-Za-z0-9._-]+\.(sql|zip)(\.gz)?(\.enc)?$/';

    public function storagePath(): string
    {
        $path = storage_path('app/backups');
        if (! is_dir($path)) {
            mkdir($path, 0755, true);
        }

        return $path;
    }

    /**
     * Run a full database dump and persist a BackupRun record.
     *
     * @throws \RuntimeException on failure
     */
    public function run(string $triggeredBy = 'manual'): BackupRun
    {
        $connection = config('database.default');
        $config = config("database.connections.{$connection}");

        if (($config['driver'] ?? null) !== 'mysql') {
            throw new \RuntimeException(__('Backup module supports MySQL/MariaDB connections only (:driver).', ['driver' => $config['driver']]));
        }

        $mysqldump = $this->mysqldumpBinary();
        // Random suffix: a manual run inside the same second as an auto run
        // must not silently overwrite the earlier dump.
        $filename = sprintf('backup-%s-%s-%s.sql.gz', $config['database'], date('Ymd-His'), bin2hex(random_bytes(2)));
        $target = $this->storagePath().DIRECTORY_SEPARATOR.$filename;

        $this->assertDiskHeadroom();

        $start = microtime(true);

        $process = new Process([
            $mysqldump,
            '--single-transaction',
            '--routines',
            '--triggers',
            '--add-drop-table',
            '--host='.($config['host'] ?? '127.0.0.1'),
            '--port='.(string) ($config['port'] ?? 3306),
            '--user='.$config['username'],
            $config['database'],
        ], null, ['MYSQL_PWD' => $config['password'] ?? '']);
        $process->setTimeout(null);

        // Stream stdout through gzencode — no intermediate .sql file and no
        // dependence on a gzip binary (Windows-safe).
        $gz = gzopen($target, 'wb9');
        if ($gz === false) {
            throw new \RuntimeException(__('Cannot write backup file to :path — check disk space and permissions.', ['path' => $target]));
        }
        $process->run(function ($type, $buffer) use ($gz) {
            if ($type === Process::OUT) {
                gzwrite($gz, $buffer);
            }
        });
        gzclose($gz);

        $duration = (int) round((microtime(true) - $start) * 1000);
        $previous = BackupRun::latest('id')->first();

        if (! $process->isSuccessful() || filesize($target) === 0) {
            @unlink($target);
            $run = BackupRun::create([
                'filename' => $filename,
                'duration_ms' => $duration,
                'status' => 'failed',
                'error' => mb_substr($process->getErrorOutput() ?: __('mysqldump produced no output'), 0, 2000),
                'triggered_by' => $triggeredBy,
            ]);

            // Alert on the success→failure transition only — the scheduler
            // retries every minute while broken; page once, not per tick.
            if (! $previous || $previous->status === 'success') {
                $this->alert(__('Database backup FAILED — :file', ['file' => $filename]), $run->error);
            }

            throw new \RuntimeException($run->error);
        }

        try {
            $final = $this->finalize($target, $duration, $triggeredBy, 'db');
        } catch (\Throwable $e) {
            @unlink($target);
            $run = BackupRun::create([
                'filename' => $filename,
                'duration_ms' => $duration,
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 2000),
                'triggered_by' => $triggeredBy,
            ]);
            if (! $previous || $previous->status === 'success') {
                $this->alert(__('Database backup FAILED — :file', ['file' => $filename]), $run->error);
            }
            throw $e;
        }

        return $final;
    }

    /**
     * Integrity + encryption + offsite + record — shared by DB and file runs.
     */
    private function finalize(string $rawPath, int $duration, string $triggeredBy, string $kind): BackupRun
    {
        // Re-read the whole artifact before declaring success — a truncated
        // gz/zip must never be marked good.
        $this->assertReadable($rawPath);

        $encrypted = BackupCrypto::enabled();
        $final = $rawPath;
        if ($encrypted) {
            $final = $rawPath.'.enc';
            BackupCrypto::encryptFile($rawPath, $final);
            @unlink($rawPath);
        }

        $run = BackupRun::create([
            'filename' => basename($final),
            'kind' => $kind,
            'size_bytes' => filesize($final),
            'sha256' => hash_file('sha256', $final),
            'encrypted' => $encrypted,
            'duration_ms' => $duration,
            'status' => 'success',
            'triggered_by' => $triggeredBy,
        ]);

        $this->publishToOffsite($final, $run);
        $this->prune();

        return $run;
    }

    /**
     * Files on disk, newest first, each annotated with its run record.
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        $runs = BackupRun::query()->get()->keyBy('filename');

        $files = collect($this->artifactPaths())
            ->map(function ($path) use ($runs) {
                $name = basename($path);
                $run = $runs->get($name);

                return [
                    'filename' => $name,
                    'kind' => $run?->kind ?? 'db',
                    'size_bytes' => filesize($path),
                    'created_at' => date('Y-m-d H:i:s', filemtime($path)),
                    'status' => $run?->status ?? 'success',
                    'duration_ms' => $run?->duration_ms,
                    'triggered_by' => $run?->triggered_by,
                    'encrypted' => (bool) ($run?->encrypted ?? str_ends_with($name, '.enc')),
                    'sha256' => $run?->sha256,
                    'uploaded_at' => $run?->uploaded_at?->toDateTimeString(),
                ];
            })
            ->sortByDesc('created_at')
            ->values();

        return $files->all();
    }

    /** @return array<int, string> all backup artifacts on disk (dumps + file archives) */
    private function artifactPaths(): array
    {
        $dir = $this->storagePath().DIRECTORY_SEPARATOR;

        return array_merge(
            glob($dir.'*.sql*') ?: [],
            glob($dir.'*.zip*') ?: []
        );
    }

    public function absolutePath(string $filename): string
    {
        if (! preg_match(self::FILENAME_PATTERN, $filename)) {
            abort(404);
        }

        $path = $this->storagePath().DIRECTORY_SEPARATOR.$filename;
        if (! is_file($path)) {
            abort(404);
        }

        return $path;
    }

    public function delete(string $filename): void
    {
        $path = $this->absolutePath($filename);
        unlink($path);
        BackupRun::where('filename', $filename)->delete();
    }

    /**
     * Drop files older than the configured retention window and cap the
     * number of kept snapshots at the configured max (oldest go first).
     */
    public function prune(): int
    {
        $removed = 0;

        $days = BackupSetting::getInt('retention_days', 14);
        if ($days >= 1) {
            $cutoff = time() - ($days * 86400);
            foreach ($this->artifactPaths() as $path) {
                if (filemtime($path) < $cutoff) {
                    unlink($path);
                    BackupRun::where('filename', basename($path))->delete();
                    $removed++;
                }
            }
        }

        $maxFiles = BackupSetting::getInt('max_files', 20);
        if ($maxFiles >= 1) {
            $files = $this->artifactPaths();
            usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
            foreach (array_slice($files, $maxFiles) as $path) {
                unlink($path);
                BackupRun::where('filename', basename($path))->delete();
                $removed++;
            }
        }

        // Byte cap — count/day limits alone can't stop disk exhaustion when
        // the DB grows (a full disk stalls InnoDB and takes production down).
        $maxBytes = BackupSetting::getInt('max_total_mb', 2048) * 1048576;
        if ($maxBytes >= 1) {
            $files = $this->artifactPaths();
            usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
            $total = 0;
            foreach ($files as $path) {
                $total += filesize($path);
                if ($total > $maxBytes) {
                    unlink($path);
                    BackupRun::where('filename', basename($path))->delete();
                    $removed++;
                }
            }
        }

        return $removed;
    }

    /**
     * Status snapshot for the UI: last run, next due, totals, binlog state.
     */
    public function status(): array
    {
        $last = BackupRun::where('status', 'success')->latest('created_at')->first();
        $interval = BackupSetting::getInt('interval_minutes', 60);

        $binlog = ['enabled' => false, 'files' => 0];
        try {
            $row = collect(DB::select("SHOW VARIABLES LIKE 'log_bin'"))->first();
            $binlog['enabled'] = strtoupper($row->Value ?? 'OFF') === 'ON';
            if ($binlog['enabled']) {
                $binlog['files'] = count(DB::select('SHOW BINARY LOGS'));
            }
        } catch (\Throwable) {
            // non-MySQL driver or no privilege — report disabled
        }

        return [
            'enabled' => BackupSetting::getBool('enabled', true),
            'interval_minutes' => $interval,
            'retention_days' => BackupSetting::getInt('retention_days', 14),
            'max_files' => BackupSetting::getInt('max_files', 20),
            'last_run' => $last,
            'next_due' => $last ? $last->created_at->copy()->addMinutes($interval)->toDateTimeString() : null,
            'total_files' => count($this->artifactPaths()),
            'binlog' => $binlog,
            'encryption' => BackupCrypto::enabled(),
            'offsite' => (bool) config('backup.offsite_path'),
        ];
    }

    /**
     * Whether an automatic dump is due right now.
     */
    public function autoDue(): bool
    {
        if (! BackupSetting::getBool('enabled', true)) {
            return false;
        }

        $last = BackupRun::where('status', 'success')->latest('created_at')->first();
        if (! $last) {
            return true;
        }

        // created_at is stamped when the dump COMPLETES — measure from its
        // start instead, and shave 10s off the interval as tolerance. Without
        // this, a 1-minute interval misses the next minute-boundary tick by
        // a second or two and effectively fires every two minutes.
        $intervalSeconds = BackupSetting::getInt('interval_minutes', 60) * 60;

        return $last->created_at
            ->subMilliseconds($last->duration_ms ?? 0)
            ->addSeconds(max($intervalSeconds - 10, 1))
            ->isPast();
    }

    /**
     * Zip uploaded files (storage/app minus volatile dirs) — restores need
     * the documents behind the DB's file pointers too.
     */
    public function runFiles(string $triggeredBy = 'auto'): ?BackupRun
    {
        $src = storage_path('app');
        $filename = sprintf('files-%s-%s.zip', date('Ymd-His'), bin2hex(random_bytes(2)));
        $target = $this->storagePath().DIRECTORY_SEPARATOR.$filename;
        $skip = ['backups', 'livewire-tmp', 'debugbar'];

        $start = microtime(true);
        $previous = BackupRun::latest('id')->first();

        try {
            $zip = new \ZipArchive();
            if ($zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException(__('Cannot create archive :path', ['path' => $target]));
            }
            $count = 0;
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                /** @var \SplFileInfo $file */
                if (! $file->isFile()) {
                    continue;
                }
                $raw = ltrim(substr($file->getPathname(), strlen($src)), DIRECTORY_SEPARATOR);
                $top = explode(DIRECTORY_SEPARATOR, $raw)[0];
                if (in_array($top, $skip, true)) {
                    continue;
                }
                $rel = str_replace(DIRECTORY_SEPARATOR, '/', $raw);
                $zip->addFile($file->getPathname(), $rel);
                $count++;
            }
            $zip->close();
            if ($count === 0 || ! is_file($target)) {
                @unlink($target);

                return null; // nothing uploaded yet — not an error
            }

            return $this->finalize($target, (int) ((microtime(true) - $start) * 1000), $triggeredBy, 'files');
        } catch (\Throwable $e) {
            @unlink($target);
            BackupRun::create([
                'filename' => $filename,
                'kind' => 'files',
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 2000),
                'triggered_by' => $triggeredBy,
            ]);
            $this->alert(__('Files backup FAILED — :file', ['file' => $filename]), $e->getMessage());
            throw $e;
        }
    }

    /**
     * Verify a stored artifact end-to-end: hash match, MAC/decrypt (if
     * encrypted), full decompress, and the mysqldump completion marker.
     *
     * @return array{ok: bool, checks: array<string, bool|null>, filename: string}
     */
    public function verify(string $filename): array
    {
        $path = $this->absolutePath($filename); // 404s on bad name
        $run = BackupRun::where('filename', $filename)->first();

        $checks = [
            'sha256' => null,
            'decrypt' => null,
            'decompress' => null,
            'dump_trailer' => null,
        ];

        if ($run?->sha256) {
            $checks['sha256'] = hash_equals($run->sha256, hash_file('sha256', $path));
        }

        $work = $path;
        $tmp = null;
        try {
            if (str_ends_with($filename, '.enc')) {
                $tmp = tempnam(sys_get_temp_dir(), 'bkpv').'.dec';
                BackupCrypto::decryptFile($path, $tmp); // throws on bad MAC
                $checks['decrypt'] = true;
                $work = $tmp;
            }

            if (str_contains($filename, '.zip')) {
                $zip = new \ZipArchive();
                $checks['decompress'] = $zip->open($work) === true;
                if ($checks['decompress']) {
                    $checks['decompress'] = $zip->numFiles > 0;
                    $zip->close();
                }
            } else {
                // Stream the full gz — catches truncation — and scan the last
                // chunk for mysqldump's "Dump completed" trailer.
                $gz = gzopen($work, 'rb');
                $ok = $gz !== false;
                $tail = '';
                if ($ok) {
                    while (! gzeof($gz)) {
                        $buf = gzread($gz, 1 << 20);
                        if ($buf === false) {
                            $ok = false;
                            break;
                        }
                        $tail = substr($tail.$buf, -8192);
                    }
                    gzclose($gz);
                }
                $checks['decompress'] = $ok;
                $checks['dump_trailer'] = $ok && str_contains($tail, 'Dump completed');
            }
        } catch (\Throwable $e) {
            if (str_ends_with($filename, '.enc')) {
                $checks['decrypt'] = false;
            } else {
                $checks['decompress'] = false;
            }
        } finally {
            if ($tmp && is_file($tmp)) {
                @unlink($tmp);
            }
        }

        $checks['sha256'] ??= true; // no stored hash → nothing to compare

        return [
            'ok' => ! in_array(false, $checks, true),
            'checks' => $checks,
            'filename' => $filename,
        ];
    }

    /**
     * Copy an artifact to the offsite location (BACKUP_OFFSITE_PATH —
     * a mounted drive, NAS share, or pull-sync staging dir). The remote
     * keeps its own bounded copy; failure alerts but never fails the run.
     */
    public function publishToOffsite(string $path, ?BackupRun $run = null): bool
    {
        $disk = $this->offsiteDisk();
        if (! $disk) {
            return false;
        }

        try {
            $disk->put('dumps/'.basename($path), fopen($path, 'rb'));
            $run?->update(['uploaded_at' => now()]);
            $this->pruneRemote($disk);

            return true;
        } catch (\Throwable $e) {
            $this->alert(__('Offsite backup upload FAILED'), basename($path).': '.$e->getMessage());

            return false;
        }
    }

    /**
     * Ship closed MariaDB binlog files next to the dumps — binlogs are the
     * point-in-time layer, and they must not die with the same disk.
     */
    public function shipBinlogs(): int
    {
        if (config('database.default') && config('database.connections.'.config('database.default').'.driver') !== 'mysql') {
            return 0;
        }

        try {
            $base = collect(DB::select("SHOW VARIABLES LIKE 'log_bin_basename'"))->first()?->Value;
            $logs = DB::select('SHOW BINARY LOGS');
        } catch (\Throwable) {
            return 0; // binlog off or no privilege — nothing to ship
        }
        if (! $base || ! $logs) {
            return 0;
        }

        $dir = dirname($base);
        $disk = $this->offsiteDisk();
        $localDir = $this->storagePath().DIRECTORY_SEPARATOR.'binlog';
        if (! is_dir($localDir)) {
            @mkdir($localDir, 0755, true);
        }

        $shipped = 0;
        foreach ($logs as $log) {
            $name = $log->Log_name;
            $src = $dir.DIRECTORY_SEPARATOR.$name;
            if (! is_file($src) || ! preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
                continue;
            }
            $dst = $localDir.DIRECTORY_SEPARATOR.$name;
            if (! is_file($dst) || filesize($dst) !== filesize($src)) {
                copy($src, $dst);
                $shipped++;
            }
            if ($disk) {
                try {
                    if (! $disk->exists('binlog/'.$name) || $disk->size('binlog/'.$name) !== filesize($src)) {
                        $disk->put('binlog/'.$name, fopen($src, 'rb'));
                    }
                } catch (\Throwable) { /* remote binlog copy is best-effort */ }
            }
        }

        return $shipped;
    }

    /** Offsite filesystem — null unless BACKUP_OFFSITE_PATH is configured. */
    private function offsiteDisk(): ?\Illuminate\Contracts\Filesystem\Filesystem
    {
        $root = config('backup.offsite_path');
        if (! $root) {
            return null;
        }
        if (! is_dir($root)) {
            @mkdir($root, 0755, true);
            if (! is_dir($root)) {
                return null; // path unmounted/unreachable — caller treats as "no offsite"
            }
        }

        return Storage::build(['driver' => 'local', 'root' => $root]);
    }

    /** Bound the remote copy the same way local prune bounds this dir. */
    private function pruneRemote(\Illuminate\Contracts\Filesystem\Filesystem $disk): void
    {
        $keep = BackupSetting::getInt('offsite_max_files', 60);
        $files = collect($disk->files('dumps'))->sort()->values();
        foreach ($files->take(max(0, $files->count() - $keep)) as $f) {
            try {
                $disk->delete($f);
            } catch (\Throwable) { /* best effort */ }
        }
    }

    /** Refuse to start a dump that could fill the disk. */
    private function assertDiskHeadroom(): void
    {
        $avg = (float) (BackupRun::where('status', 'success')->where('size_bytes', '>', 0)
            ->latest('id')->limit(5)->avg('size_bytes') ?: (50 * 1048576));
        $floor = max($avg * 3, BackupSetting::getInt('min_free_mb', 256) * 1048576);
        $free = disk_free_space($this->storagePath());
        if ($free !== false && $free < $floor) {
            throw new \RuntimeException(sprintf(
                __('Insufficient disk space for backup: %.0f MB free, need %.0f MB'),
                $free / 1048576, $floor / 1048576
            ));
        }
    }

    /** Prove the artifact reads back fully — catches truncated writes. */
    private function assertReadable(string $path): void
    {
        if (str_ends_with($path, '.zip')) {
            $zip = new \ZipArchive();
            $ok = $zip->open($path) === true;
            if ($ok) {
                $zip->close();
            }
            if (! $ok) {
                throw new \RuntimeException(__('Backup archive failed post-write verification.'));
            }

            return;
        }

        $gz = gzopen($path, 'rb');
        if ($gz === false) {
            throw new \RuntimeException(__('Backup file failed post-write verification (unreadable).'));
        }
        while (! gzeof($gz)) {
            if (gzread($gz, 1 << 20) === false) {
                gzclose($gz);
                throw new \RuntimeException(__('Backup file is corrupt (gz decompress failed).'));
            }
        }
        gzclose($gz);
    }

    /**
     * Page ops on backup trouble. Alerts are platform-global (a dump spans
     * every company), so the company-scoped notifications dispatcher is the
     * wrong channel — SMTP to BACKUP_ALERT_EMAIL plus a hard log line.
     */
    public function alert(string $subject, string $body): void
    {
        Log::error('[backup] '.$subject, ['body' => $body]);

        if ($to = config('backup.alert_email')) {
            try {
                Mail::to($to)->send(new BackupAlertMail($subject, $body));
            } catch (\Throwable $e) {
                Log::warning('[backup] alert mail failed', ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Resolve the dump binary from ops-controlled sources only. The old
     * `mysqldump_path` DB setting let a backup.manage holder point the
     * process at ANY executable on the box — a command-execution hole.
     * BACKUP_MYSQLDUMP_PATH (server env) is the only override now, and it
     * must still be named mysqldump.
     */
    private function mysqldumpBinary(): string
    {
        $candidates = array_filter([
            config('backup.mysqldump_path'),
            'C:\\xampp\\mysql\\bin\\mysqldump.exe',
            'mysqldump',
        ]);

        foreach ($candidates as $candidate) {
            if ($candidate !== 'mysqldump'
                && ! preg_match('/^mysqldump(\.exe)?$/i', basename($candidate))) {
                continue; // not a dump binary — refuse to exec it
            }
            if (is_file($candidate) || $candidate === 'mysqldump') {
                return $candidate;
            }
        }

        throw new \RuntimeException(__('mysqldump binary not found — set BACKUP_MYSQLDUMP_PATH in .env.'));
    }
}
