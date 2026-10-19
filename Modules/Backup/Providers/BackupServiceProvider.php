<?php

namespace Modules\Backup\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Backup\Console\Commands\AutoBackupCommand;
use Modules\Backup\Console\Commands\DecryptBackupCommand;
use Modules\Backup\Console\Commands\FilesBackupCommand;
use Modules\Backup\Console\Commands\RunBackupCommand;
use Modules\Backup\Console\Commands\ShipBinlogsCommand;
use Modules\Backup\Console\Commands\VerifyBackupCommand;
use Modules\Backup\Http\Middleware\RequireBackupPermission;

class BackupServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'backup');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        $this->app['router']->aliasMiddleware('backup.permission', RequireBackupPermission::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                RunBackupCommand::class,
                AutoBackupCommand::class,
                FilesBackupCommand::class,
                VerifyBackupCommand::class,
                DecryptBackupCommand::class,
                ShipBinlogsCommand::class,
            ]);

            // Module-owned schedule — removing the folder removes the jobs
            // with it; core routes/console.php is never touched.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('backup:auto')->everyMinute()->withoutOverlapping();
                $schedule->command('backup:files')->dailyAt('02:20')->withoutOverlapping();
                $schedule->command('backup:ship-binlogs')->dailyAt('02:40')->withoutOverlapping();
            });
        }
    }
}
