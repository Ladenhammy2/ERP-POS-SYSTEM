<?php

namespace Modules\Backup\Console\Commands;

use Illuminate\Console\Command;
use Modules\Backup\Services\BackupService;

class ShipBinlogsCommand extends Command
{
    protected $signature = 'backup:ship-binlogs';

    protected $description = 'Copy closed MariaDB binary logs to the backup store/offsite — point-in-time recovery material';

    public function handle(BackupService $service): int
    {
        $count = $service->shipBinlogs();
        $this->info($count > 0 ? "Shipped {$count} binlog file(s)." : 'Binlogs up to date (or disabled).');

        return self::SUCCESS;
    }
}
