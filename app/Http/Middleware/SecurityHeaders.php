<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds security response headers to every request:
 *
 *  - Strict-Transport-Security  — force HTTPS once TLS is terminated
 *    (browsers ignore it over plain HTTP, so it is safe to always send)
 *  - X-Content-Type-Options     — stop MIME sniffing (uploaded files
 *    can't be reinterpreted as scripts)
 *  - X-Frame-Options            — clickjacking protection
 *  - Referrer-Policy            — don't leak URLs to third parties
 *  - Permissions-Policy         — lock down powerful browser APIs;
 *    camera stays allowed for in-app barcode/QR scanning (POS label
 *    scans, HRM check-ins), geolocation for geofenced attendance
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        // The legacy auditor is dead in every modern browser and 'mode=block'
        // could be abused to inject — pin it off deterministically (older
        // vhosts still send '1; mode=block').
        $response->headers->set('X-XSS-Protection', '0');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(self), microphone=(), geolocation=(self)');
        // Cross-origin isolation: nobody can hold a window reference to us
        // (opener attacks), and nobody can no-cors hotlink our resources.
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');
        $response->headers->remove('X-Powered-By');
        // Removing it from the bag isn't enough — expose_php=On makes the
        // SAPI re-add it after the response is built. Clear PHP's queued
        // header too (before send, so it never reaches the wire).
        header_remove('X-Powered-By');

        $this->applyCsp($response);

        return $response;
    }

    /**
     * Content-Security-Policy — XSS containment. 'self'-only everywhere
     * possible; style-src keeps 'unsafe-inline' because React writes
     * style="" attributes. In dev (Vite hot) script-src/connect-src are
     * loosened for the react-refresh preamble and the HMR websocket —
     * production builds emit neither, so the shipped policy stays tight.
     * Report-Only until CSP_ENFORCE=true: violations report to
     * /api/csp-report and the console without blocking resources.
     */
    protected function applyCsp(Response $response): void
    {
        $hot = app(\Illuminate\Foundation\Vite::class)->isRunningHot();
        $hotOrigin = $hot ? rtrim(trim((string) @file_get_contents(public_path('hot'))), '/') : null;
        $hotWs = $hotOrigin ? preg_replace('#^http#', 'ws', $hotOrigin) : null;

        $scriptSrc = "'self'" . ($hot ? " 'unsafe-inline' {$hotOrigin}" : '');
        $styleSrc = "'self' 'unsafe-inline' https://fonts.googleapis.com" . ($hot ? " {$hotOrigin}" : '');
        $fontSrc = "'self' data: https://fonts.gstatic.com" . ($hot ? " {$hotOrigin}" : '');
        $imgSrc = "'self' data: blob:" . ($hot ? " {$hotOrigin}" : '');
        $connectSrc = "'self'" . ($hot ? " {$hotOrigin} {$hotWs}" : '');

        $policy = implode('; ', [
            "default-src 'self'",
            "script-src {$scriptSrc}",
            "style-src {$styleSrc}",
            "img-src {$imgSrc}",
            "font-src {$fontSrc}",
            "connect-src {$connectSrc}",
            "worker-src 'self' blob:",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            'report-uri ' . url('/api/csp-report'),
        ]);

        $header = config('security.csp_enforce')
            ? 'Content-Security-Policy'
            : 'Content-Security-Policy-Report-Only';

        $response->headers->set($header, $policy);
    }
}
