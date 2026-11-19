<?php

namespace Modules\LoyaltyPromotions\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\LoyaltyPromotions\Console\Commands\ExpireLoyaltyPointsCommand;
use Modules\LoyaltyPromotions\Console\Commands\RecalculateLoyaltyTiersCommand;
use Modules\LoyaltyPromotions\Http\Middleware\RequireLoyaltyPermission;

class LoyaltyPromotionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('loyalty.service', function () {
            return new \Modules\LoyaltyPromotions\Services\LoyaltyService();
        });
        $this->app->singleton('loyalty.pricing', function () {
            return new \Modules\LoyaltyPromotions\Services\PricingEngine();
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        $this->app['router']->aliasMiddleware('loyalty.permission', RequireLoyaltyPermission::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                ExpireLoyaltyPointsCommand::class,
                RecalculateLoyaltyTiersCommand::class,
            ]);

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('loyalty:expire-points')->dailyAt('01:30');
                $schedule->command('loyalty:recalc-tiers')->dailyAt('02:00');
            });
        }
    }
}
