<?php

namespace Modules\Labels\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Labels\Http\Middleware\RequireLabelPermission;

class LabelsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        $this->app['router']->aliasMiddleware('label.permission', RequireLabelPermission::class);
    }
}
