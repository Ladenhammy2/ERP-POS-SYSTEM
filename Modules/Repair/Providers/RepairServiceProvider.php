<?php

namespace Modules\Repair\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Repair\Http\Middleware\RequireRepairPermission;

class RepairServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'repair');

        $this->app['router']->aliasMiddleware('repair.permission', RequireRepairPermission::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Modules\Repair\Console\Commands\AnonymizeClosedJobs::class,
            ]);
        }

        // Nightly retention sweep — vanishes with the module.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('repair:anonymize-jobs')->dailyAt('02:10')->withoutOverlapping();
        });
    }
}
