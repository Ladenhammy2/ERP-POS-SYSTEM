<?php

namespace Modules\Backup\Console\Commands;

use Illuminate\Console\Command;
use Modules\Backup\Support\BackupCrypto;

class DecryptBackupCommand extends Command
{
    // scope-exempt: platform worker — operates on a backup archive, not tenant rows.

    protected $signature = 'backup:decrypt {file : backup filename in storage/app/backups, or a full path to an .enc file}
                                         {--out= : output path (default: same dir, .enc stripped)}';

    protected $description = 'Decrypt an .enc backup artifact — needs BACKUP_ENCRYPTION_KEY';

    public function handle(): int
    {
        $arg = $this->argument('file');

        // Accept either a bare backup filename or a full path (e.g. pulled
        // down from the offsite store on a recovery machine).
        $src = is_file($arg)
            ? $arg
            : storage_path('app/backups/'.$arg);

        if (! is_file($src)) {
            $this->error(__('File not found: :file', ['file' => $arg]));

            return self::FAILURE;
        }
        if (! str_ends_with($src, '.enc')) {
            $this->warn(__(':file is not encrypted — nothing to do.', ['file' => $src]));

            return self::FAILURE;
        }

        $out = $this->option('out') ?: substr($src, 0, -4);

        try {
            BackupCrypto::decryptFile($src, $out);
        } catch (\Throwable $e) {
            $this->error(__('Decryption failed: :error', ['error' => $e->getMessage()]));

            return self::FAILURE;
        }

        $this->info(__('Decrypted → :file (:size KB)', ['file' => $out, 'size' => number_format(filesize($out) / 1024, 1)]));
        $this->line(__('Next: gunzip it and import — see docs/ for the restore runbook.'));

        return self::SUCCESS;
    }
}
