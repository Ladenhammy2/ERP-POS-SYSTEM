<?php

namespace Modules\SystemMonitor\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\SystemMonitor\Services\IpBlockService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses requests from actively-blocked IPs before any real work runs.
 * Pushed onto the `web` group by the module provider — it covers the SPA,
 * /api/login and every web route; unplugging the module removes the
 * gate entirely. The check is a cached map lookup (60s TTL), so the hot
 * path costs nothing.
 *
 * Runs after StartSession (middleware priority), so it can tell a signed-in
 * user from a guest: auto bans only stop guests (sign-in attempts) — users
 * already signed in on a shared carrier IP keep working. Manual bans stop
 * everyone.
 */
class BlockBannedIp
{
    public function handle(Request $request, Closure $next): Response
    {
        if ((bool) config('systemmonitor.ip_blocking.enabled', true)
            && app(IpBlockService::class)->isBlocked($request->ip(), $request->user() !== null)) {
            abort(403, __('Access from this network has been blocked.'));
        }

        return $next($request);
    }
}
