<?php

namespace Modules\Accounting\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Accounting\Console\Commands\AccountingBackfillCommand;
use Modules\Accounting\Console\Commands\AccountingRepairCommand;
use Modules\Accounting\Console\Commands\AccountingVerifyCommand;
use Modules\Accounting\Console\Commands\PayrollRepostCommand;
use Modules\Accounting\Http\Middleware\RequireAccountingPermission;
use Modules\Accounting\Services\PostingService;

class AccountingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'accounting');

        // Bridge for core posting calls — App\Support\AccountingPoster
        // forwards every poster call to this binding and no-ops when the
        // module is absent or disabled.
        $this->app->bind('accounting.poster', PostingService::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        $this->app['router']->aliasMiddleware('accounting.permission', RequireAccountingPermission::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                AccountingBackfillCommand::class,
                AccountingRepairCommand::class,
                AccountingVerifyCommand::class,
                PayrollRepostCommand::class,
            ]);
        }
    }
}
