<?php

namespace Modules\Backup\Console\Commands;

use Illuminate\Console\Command;
use Modules\Backup\Services\BackupService;

class FilesBackupCommand extends Command
{
    // scope-exempt: platform worker — operates on the whole filesystem tree, not tenant rows.

    protected $signature = 'backup:files';

    protected $description = 'Daily archive of uploaded files (storage/app minus volatile dirs) → encrypted zip';

    public function handle(BackupService $service): int
    {
        try {
            $run = $service->runFiles('auto');
        } catch (\Throwable $e) {
            $this->error("Files backup failed: {$e->getMessage()}");

            return self::FAILURE;
        }

        if (! $run) {
            $this->info('No uploaded files to archive yet.');

            return self::SUCCESS;
        }

        $size = number_format($run->size_bytes / 1024, 1);
        $this->info("Files backup complete: {$run->filename} ({$size} KB)");

        return self::SUCCESS;
    }
}
