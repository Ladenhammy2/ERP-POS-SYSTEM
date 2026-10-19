<?php

namespace Modules\SystemMonitor\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Samples API response times into a fixed-key cache aggregate that the
 * collector drains each minute. Registered on the `web` group by the
 * module provider — unplugging the module removes it with no core edits.
 *
 * Two atomic increments (count + milliseconds) under fixed keys; the
 * collector Cache::pull()s both and stores their ratio. One write pair
 * per sampled request — trivial next to the session write every request
 * already performs.
 */
class TrackRequestMetrics
{
    private float $startedAt = 0.0;

    public function handle(Request $request, Closure $next): Response
    {
        $this->startedAt = microtime(true);

        return $next($request);
    }

    public function terminate(Request $request, $response): void
    {
        if (! $this->startedAt) {
            return;
        }

        $rate = (int) config('systemmonitor.response_sample_rate', 5);
        if ($rate > 1 && random_int(1, $rate) !== 1) {
            return;
        }

        $ms = (int) round((microtime(true) - $this->startedAt) * 1000);

        try {
            Cache::add('sm:rt:n', 0);
            Cache::add('sm:rt:ms', 0);
            Cache::increment('sm:rt:n');
            Cache::increment('sm:rt:ms', $ms);
        } catch (\Throwable $e) {
            // Metrics must never break the request being measured.
        }
    }
}
