<?php

namespace Modules\Localization\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

/**
 * Language endpoints for the SPA — public dictionary/locale-list reads
 * (translation strings are non-sensitive, like the login page itself),
 * own-preference writes for signed-in users, and a session-only choice
 * for guests so login-page errors can localize too.
 */
class LocaleController extends Controller
{
    /** Available languages — the switcher's source of truth. */
    public function locales(): JsonResponse
    {
        $locales = collect((array) config('localization.locales', []))
            ->map(fn (array $meta, string $code) => [
                'code' => $code,
                'name' => $meta['name'] ?? $code,
                'native' => $meta['native'] ?? $meta['name'] ?? $code,
                'dir' => $meta['dir'] ?? 'ltr',
            ])
            ->values();

        return response()->json([
            'default' => config('localization.default', 'en'),
            'locales' => $locales,
        ]);
    }

    /**
     * Frontend dictionary — English-as-key map for one locale.
     * Near-static content; short-cached, not user-scoped.
     */
    public function dictionary(string $locale): JsonResponse
    {
        $supported = array_keys((array) config('localization.locales', []));
        if (! in_array($locale, $supported, true)) {
            return response()->json(['message' => 'Unknown language.'], 404);
        }

        $path = __DIR__."/../../Resources/locales/{$locale}.json";
        // mtime in the key auto-busts the entry when the dictionary file is
        // edited — the 5-min TTL only ever serves a stale file within one
        // request's stat-cache window, never across an edit.
        $version = is_file($path) ? (int) filemtime($path) : 0;
        $strings = Cache::remember("lang:dict:{$locale}:{$version}", now()->addMinutes(5), function () use ($path) {
            if (! is_file($path)) {
                return [];
            }
            return json_decode((string) file_get_contents($path), true) ?: [];
        });

        return response()->json([
            'locale' => $locale,
            'dir' => config("localization.locales.{$locale}.dir", 'ltr'),
            'strings' => $strings,
        ]);
    }

    /** The effective preference — user, then guest session, then default. */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $locale = $user?->locale
            ?? $request->session()->get('ui_locale')
            ?? config('localization.default', 'en');

        return response()->json([
            'locale' => $locale,
            'dir' => config("localization.locales.{$locale}.dir", 'ltr'),
            'authenticated' => (bool) $user,
        ]);
    }

    /** Persist the signed-in user's preference. */
    public function update(Request $request): JsonResponse
    {
        $supported = array_keys((array) config('localization.locales', []));
        $data = Validator::make($request->all(), [
            'locale' => ['required', 'string', 'in:'.implode(',', $supported)],
        ])->validate();

        $request->user()->forceFill(['locale' => $data['locale']])->save();
        $request->session()->put('ui_locale', $data['locale']);

        return response()->json([
            'locale' => $data['locale'],
            'dir' => config("localization.locales.{$data['locale']}.dir", 'ltr'),
        ]);
    }

    /** Guest (pre-login) choice — session only, nothing persisted to the user. */
    public function guestLocale(Request $request): JsonResponse
    {
        $supported = array_keys((array) config('localization.locales', []));
        $data = Validator::make($request->all(), [
            'locale' => ['required', 'string', 'in:'.implode(',', $supported)],
        ])->validate();

        $request->session()->put('ui_locale', $data['locale']);

        return response()->json([
            'locale' => $data['locale'],
            'dir' => config("localization.locales.{$data['locale']}.dir", 'ltr'),
        ]);
    }
}
