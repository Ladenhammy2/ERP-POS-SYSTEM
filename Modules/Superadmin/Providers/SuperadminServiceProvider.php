<?php

namespace Modules\Superadmin\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Superadmin\Http\Middleware\EnforceSubscription;
use Modules\Superadmin\Http\Middleware\RequireSuperadmin;
use Modules\Superadmin\Http\Middleware\RequireSuperadminPermission;
use Modules\Superadmin\Services\SubscriptionGate;
use Modules\Superadmin\Services\SubscriptionService;

class SuperadminServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SubscriptionService::class);
        // Core reads this binding in ModuleController::enabled() to filter
        // module visibility by the tenant's package. Unbound = no-op.
        $this->app->singleton('superadmin.gating', fn ($app) => new SubscriptionGate($app->make(SubscriptionService::class)));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'superadmin');

        $router = $this->app['router'];
        $router->aliasMiddleware('superadmin', RequireSuperadmin::class);
        $router->aliasMiddleware('superadmin.permission', RequireSuperadminPermission::class);

        // Subscription write-lock + package limits for every web request —
        // pushed here so the enforcement disappears with the module folder.
        // Must go through the HTTP Kernel (not Router::pushMiddlewareToGroup):
        // the Kernel owns the canonical group list and re-syncs it to the
        // router whenever it resolves — in tests it resolves AFTER providers
        // boot, which would wipe a router-level push.
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $kernel->appendMiddlewareToGroup('web', EnforceSubscription::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Modules\Superadmin\Console\CheckSubscriptionsCommand::class,
                \Modules\Superadmin\Console\PurgeUnverifiedTenantsCommand::class,
                \Modules\Superadmin\Console\PurgePaymentProofsCommand::class,
            ]);
        }

        // Daily expiry sweep + renewal warnings — vanishes with the module.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('superadmin:check-subscriptions')->daily()->withoutOverlapping();
            $schedule->command('superadmin:purge-unverified-tenants')->daily()->withoutOverlapping();
            $schedule->command('superadmin:purge-payment-proofs')->daily()->withoutOverlapping();
        });
    }
}
