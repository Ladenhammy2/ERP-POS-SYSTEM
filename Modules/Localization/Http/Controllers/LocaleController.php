<?php

namespace Modules\Localization\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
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
     * Public read; the response body is assembled from the raw file so a
     * ~1.5MB dictionary never pays decode+encode per request.
     */
    public function dictionary(Request $request, string $locale)
    {
        // Read-only and session-free — release the session lock NOW so this
        // (large) transfer can't serialize other same-session requests behind
        // it (file/cookie drivers queue on the lock).
        if ($request->hasSession()) {
            $request->session()->save();
        }

        $supported = array_keys((array) config('localization.locales', []));
        if (! in_array($locale, $supported, true)) {
            return response()->json(['message' => 'Unknown language.'], 404);
        }

        $path = __DIR__."/../../Resources/locales/{$locale}.json";
        // Concatenation keeps the response byte-identical to the file —
        // decode()->encode() round-tripping 11k strings per request is pure
        // overhead, and a DB cache blob is slower than the disk read itself.
        $strings = is_file($path) ? (string) file_get_contents($path) : '{}';
        $dir = config("localization.locales.{$locale}.dir", 'ltr');

        return response(
            '{"locale":"'.$locale.'","dir":"'.$dir.'","strings":'.$strings.'}',
            200,
            ['Content-Type' => 'application/json']
        );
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
