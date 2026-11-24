<?php

namespace Modules\Backup\Console\Commands;

use Illuminate\Console\Command;
use Modules\Backup\Services\BackupService;

class VerifyBackupCommand extends Command
{
    // scope-exempt: platform worker — verifies a backup archive, not tenant rows.

    protected $signature = 'backup:verify {filename : backup file to verify}';

    protected $description = 'Verify a backup artifact — hash match, decrypt, full decompress, dump trailer';

    public function handle(BackupService $service): int
    {
        $result = $service->verify($this->argument('filename'));

        foreach ($result['checks'] as $check => $ok) {
            $icon = $ok === true ? '✓' : ($ok === false ? '✗' : '—');
            $this->line("  {$icon} {$check}");
        }

        if (! $result['ok']) {
            $this->error(__('FAILED: :file — do not rely on this backup.', ['file' => $result['filename']]));

            return self::FAILURE;
        }

        $this->info(__('OK: :file verified.', ['file' => $result['filename']]));

        return self::SUCCESS;
    }
}
