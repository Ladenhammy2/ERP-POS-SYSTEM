<?php

namespace Modules\Assets\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Assets\Http\Middleware\RequireAssetPermission;

class AssetsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        $this->app['router']->aliasMiddleware('asset.permission', RequireAssetPermission::class);
    }
}
