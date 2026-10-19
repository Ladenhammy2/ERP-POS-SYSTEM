<?php

namespace Modules\Notifications\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Notifications\Http\Middleware\RequireNotificationPermission;
use Modules\Notifications\Services\DispatchService;

class NotificationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Core calls the engine through App\Support\NotificationDispatcher,
        // which resolves this binding — removing the module simply unbinds it.
        $this->app->singleton('notifications.dispatcher', fn () => new DispatchService());
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'notifications');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        $this->app['router']->aliasMiddleware('notification.permission', RequireNotificationPermission::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Modules\Notifications\Console\LowStockAlertCommand::class,
                \Modules\Notifications\Console\ExpiryAlertCommand::class,
                \Modules\Notifications\Console\DailySalesSummaryCommand::class,
                \Modules\Notifications\Console\CustomerStatementCommand::class,
                \Modules\Notifications\Console\PurgeLogsCommand::class,
            ]);
        }

        // Scheduled internal alerts — registered here so they vanish with
        // the module folder.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('notifications:low-stock')->hourly()->withoutOverlapping();
            $schedule->command('notifications:expiry-alerts')->hourly()->withoutOverlapping();
            $schedule->command('notifications:daily-summary')->hourly()->withoutOverlapping();
            $schedule->command('notifications:customer-statements')->monthlyOn(1, '08:00')->withoutOverlapping();
            $schedule->command('notifications:purge-logs')->monthlyOn(1, '03:00')->withoutOverlapping();
        });
    }
}
