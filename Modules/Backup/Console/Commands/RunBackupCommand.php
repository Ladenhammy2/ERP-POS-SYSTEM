<?php

namespace Modules\Backup\Console\Commands;

use Illuminate\Console\Command;
use Modules\Backup\Services\BackupService;

class RunBackupCommand extends Command
{
    // scope-exempt: platform worker — operates on the whole database/filesystem, not tenant rows.

    protected $signature = 'backup:run';

    protected $description = 'Run a full database backup now (mysqldump → storage/app/backups)';

    public function handle(BackupService $service): int
    {
        try {
            $run = $service->run('cli');
        } catch (\Throwable $e) {
            $this->error("Backup failed: {$e->getMessage()}");

            return self::FAILURE;
        }

        $size = number_format($run->size_bytes / 1024, 1);

        $this->info("Backup complete: {$run->filename} ({$size} KB in {$run->duration_ms}ms)");

        return self::SUCCESS;
    }
}
