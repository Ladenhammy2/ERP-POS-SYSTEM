<?php

namespace Modules\Localization\Providers;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\ServiceProvider;
use Modules\Localization\Console\Commands\ExtractTranslations;
use Modules\Localization\Http\Middleware\RequireLocalizationEnabled;
use Modules\Localization\Http\Middleware\SetUserLocale;

class LocalizationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'localization');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        $this->app['router']->aliasMiddleware('localization.enabled', RequireLocalizationEnabled::class);

        /*
         * App::setLocale() per request — appended to the web group so it
         * covers every route (same pattern as the Superadmin module's
         * EnforceSubscription append). Auth-dependent reads resolve
         * because this lands after StartSession.
         */
        $kernel = $this->app->make(Kernel::class);
        $kernel->appendMiddlewareToGroup('web', SetUserLocale::class);

        /*
         * The frontend dictionaries double as PHP JSON translations —
         * __() in controllers/blade resolves English-sentence keys
         * through the same {locale}.json files that feed React t().
         */
        Lang::addJsonPath(__DIR__.'/../Resources/locales');

        /*
         * Backend language lines — every Resources/lang/{locale}/{group}.php
         * flattens into `Lang::addLines('group.key', locale)`, so the
         * module can supply validation/auth/passwords messages without
         * publishing into the app's lang/ directory. Removing the module
         * removes the lines with it.
         */
        $langDir = __DIR__.'/../Resources/lang';
        if (is_dir($langDir)) {
            foreach (glob($langDir.'/*', GLOB_ONLYDIR) ?: [] as $localeDir) {
                $locale = basename($localeDir);
                $flat = [];
                foreach (glob($localeDir.'/*.php') ?: [] as $file) {
                    $group = basename($file, '.php');
                    $lines = require $file;
                    if (! is_array($lines)) {
                        continue;
                    }
                    foreach (\Illuminate\Support\Arr::dot($lines) as $key => $value) {
                        $flat["{$group}.{$key}"] = $value;
                    }
                }
                if ($flat !== []) {
                    Lang::addLines($flat, $locale);
                }
            }
        }

        if ($this->app->runningInConsole()) {
            $this->commands([ExtractTranslations::class]);
        }
    }
}
