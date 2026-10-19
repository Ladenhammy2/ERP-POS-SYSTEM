<?php

namespace App\Providers;

use App\Support\Modules;
use Illuminate\Support\ServiceProvider;

/**
 * Registers each enabled module's service providers.
 *
 * Module providers do their own loadRoutesFrom / loadMigrationsFrom /
 * loadViewsFrom / commands() — this provider only decides which modules
 * boot, based on each module's module.json + modules_statuses.json.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach (Modules::enabled() as $module) {
            foreach ($module['providers'] ?? [] as $provider) {
                if (class_exists($provider)) {
                    $this->app->register($provider);
                }
            }
        }
    }
}
