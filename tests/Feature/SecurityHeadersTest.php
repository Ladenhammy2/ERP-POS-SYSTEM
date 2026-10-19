<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_baseline_security_headers_are_set_on_every_response(): void
    {
        $response = $this->get('/');

        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-XSS-Protection', '0');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $response->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $response->assertHeader('X-Permitted-Cross-Domain-Policies', 'none');
        $this->assertFalse($response->headers->has('X-Powered-By'));
    }

    public function test_csp_ships_report_only_by_default(): void
    {
        $response = $this->get('/');

        $response->assertHeader('Content-Security-Policy-Report-Only');
        $this->assertFalse($response->headers->has('Content-Security-Policy'));

        $policy = $response->headers->get('Content-Security-Policy-Report-Only');
        foreach ([
            "default-src 'self'",
            "script-src 'self'",
            "object-src 'none'",
            "frame-ancestors 'self'",
            'report-uri /api/csp-report',
        ] as $directive) {
            $this->assertStringContainsString($directive, $policy);
        }
    }

    public function test_csp_enforces_when_flagged(): void
    {
        config(['security.csp_enforce' => true]);

        $response = $this->get('/');

        $response->assertHeader('Content-Security-Policy');
        $this->assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));
    }

    public function test_csp_report_sink_accepts_reports_without_csrf(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->with('csp.violation', \Mockery::on(fn ($ctx) =>
                ($ctx['directive'] ?? '') === "script-src 'self'"
                && ($ctx['blocked'] ?? '') === 'eval'
            ));

        $this->postJson('/api/csp-report', [
            'csp-report' => [
                'document-uri' => 'http://localhost/pay/',
                'violated-directive' => "script-src 'self'",
                'blocked-uri' => 'eval',
                'source-file' => 'http://localhost/pay/build/app.js',
            ],
        ])->assertNoContent();
    }
}
