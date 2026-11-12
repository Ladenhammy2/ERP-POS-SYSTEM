<?php

namespace Modules\Backup\Console\Commands;

use Illuminate\Console\Command;
use Modules\Backup\Services\BackupService;

class AutoBackupCommand extends Command
{
    // scope-exempt: platform worker — operates on the whole database/filesystem, not tenant rows.

    protected $signature = 'backup:auto';

    protected $description = 'Scheduled tick (every minute) — runs a dump when the configured interval has elapsed';

    public function handle(BackupService $service): int
    {
        if (! $service->autoDue()) {
            $this->info('Backup not due.');

            return self::SUCCESS;
        }

        try {
            $run = $service->run('auto');
        } catch (\Throwable $e) {
            $this->error("Auto backup failed: {$e->getMessage()}");

            return self::FAILURE;
        }

        $size = number_format($run->size_bytes / 1024, 1);

        $this->info("Auto backup complete: {$run->filename} ({$size} KB)");

        return self::SUCCESS;
    }
}
