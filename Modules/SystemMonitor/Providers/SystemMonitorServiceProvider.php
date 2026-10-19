<?php

namespace Modules\SystemMonitor\Providers;

use Illuminate\Auth\Events\Login;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\SystemMonitor\Http\Middleware\BlockBannedIp;
use Modules\SystemMonitor\Http\Middleware\RequireSystemMonitorPermission;
use Modules\SystemMonitor\Http\Middleware\TrackRequestMetrics;
use Modules\SystemMonitor\Listeners\DetectNewDevice;

class SystemMonitorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'systemmonitor');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        $this->app['router']->aliasMiddleware('system_monitor.permission', RequireSystemMonitorPermission::class);

        // Web-group middleware — must go through the HTTP Kernel, not
        // the router: Kernel::syncMiddlewareToRouter() overwrites the
        // router's group table on every request, so router-level pushes
        // are silently lost.
        $this->callAfterResolving(HttpKernel::class, function (HttpKernel $kernel) {
            $kernel->appendMiddlewareToGroup('web', TrackRequestMetrics::class);
            $kernel->prependMiddlewareToGroup('web', BlockBannedIp::class);
            // Priority list entry too: SortedMiddleware pulls listed
            // middleware ahead of unlisted tail middleware — the auth
            // redirect would beat the ban otherwise. The list keys auth
            // by the CONTRACT (AuthenticatesRequests), not the concrete.
            $kernel->addToMiddlewarePriorityBefore(
                \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
                BlockBannedIp::class
            );
        });

        // Device trust — watches Login events from Auth::attempt. Removing
        // the module folder unregisters the listener with no core edits.
        Event::listen(Login::class, DetectNewDevice::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Modules\SystemMonitor\Console\CollectMetricsCommand::class,
            ]);
        }

        // Registered here so the schedule vanishes with the module folder.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('system-monitor:collect')->everyMinute()->withoutOverlapping();
        });
    }
}
