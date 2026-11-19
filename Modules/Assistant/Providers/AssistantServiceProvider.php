<?php

namespace Modules\Assistant\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Assistant\Http\Middleware\RequireAssistantPermission;

class AssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'assistant');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        $this->app['router']->aliasMiddleware('assistant.permission', RequireAssistantPermission::class);
    }
}
