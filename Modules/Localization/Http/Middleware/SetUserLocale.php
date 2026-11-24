<?php

namespace Modules\Localization\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the signed-in user's language preference (users.locale) — or a
 * guest's session choice — to App::setLocale for the request, so every
 * __()/Validator message resolves in their language. Appended to the
 * `web` group by the module's provider; mirrors SetCompanyTimezone.
 */
class SetUserLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $supported = array_keys((array) config('localization.locales', []));
        $locale = $request->user()?->locale
            ?? $request->session()->get('ui_locale')
            ?? config('localization.default', 'en');

        App::setLocale(in_array($locale, $supported, true) ? $locale : config('localization.default', 'en'));

        return $next($request);
    }
}
