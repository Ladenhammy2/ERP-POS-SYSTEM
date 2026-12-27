<?php

namespace App\Support;

/**
 * Same-origin URL emission for authed media/download endpoints.
 *
 * Absolute URLs derived from APP_URL pin the configured host — but users
 * reach the app by whatever origin they browsed to (localhost, the dev
 * LAN IP, a reverse-proxy vhost). An <img src> or link pointing at
 * APP_URL's host sends NO session cookie (cookies are origin-bound) and
 * can even hit the http→https 301 and die on a self-signed cert.
 *
 * Root-relative paths (/pay/api/media/...) resolve against the user's
 * current origin, so the session always rides and no scheme upgrade
 * ever fires. Only use this for endpoints the SPA itself calls — mail
 * or off-origin contexts still need absolute URLs.
 */
class AppUrl
{
    /**
     * 'api/media/logos/x.webp' → '/pay/api/media/logos/x.webp'
     * (the APP_URL path prefix, '/pay' on this install, is preserved;
     * root installs produce '/api/media/...').
     */
    public static function rootRelative(string $path): string
    {
        $parsed = parse_url(url($path));

        return ($parsed['path'] ?? '/' . ltrim($path, '/'));
    }
}
