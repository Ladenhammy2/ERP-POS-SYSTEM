<?php

namespace Modules\Crm\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Console\Commands\AnonymizeContactsCommand;
use Modules\Crm\Console\Commands\DispatchCampaignsCommand;
use Modules\Crm\Console\Commands\GenerateOverdueFollowupsCommand;
use Modules\Crm\Http\Middleware\CrmPortalAuth;
use Modules\Crm\Http\Middleware\RequireCrmPermission;

class CrmServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'crm');

        $this->app['router']->aliasMiddleware('crm.permission', RequireCrmPermission::class);
        $this->app['router']->aliasMiddleware('crm.portal', CrmPortalAuth::class);

        // Portal contacts aren't Auth users, so the core per-user API
        // ceiling (ApiRateLimit) skips them. Key on the portal contact —
        // not the IP — so a customer office behind one NAT address doesn't
        // share a single budget; IP is only the pre-login fallback.
        $portalKey = fn (Request $r) => 'portal:'.($r->session()->get('crm_contact_id') ?: $r->ip());
        RateLimiter::for('crm-portal', fn (Request $r) => Limit::perMinute(60)->by($portalKey($r)));
        // PDF rendering is the most expensive request class in the app.
        RateLimiter::for('crm-portal-pdf', fn (Request $r) => Limit::perMinute(10)->by($portalKey($r)));

        if ($this->app->runningInConsole()) {
            $this->commands([
                AnonymizeContactsCommand::class,
                DispatchCampaignsCommand::class,
                GenerateOverdueFollowupsCommand::class,
            ]);

            // Module-owned schedules — removing the folder removes the jobs
            // with it; core routes/console.php is never touched.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('crm:dispatch-campaigns')->everyFiveMinutes();
                $schedule->command('crm:generate-overdue-followups')->dailyAt('08:00');
                $schedule->command('crm:anonymize-contacts')->dailyAt('02:30');
            });
        }
    }
}
