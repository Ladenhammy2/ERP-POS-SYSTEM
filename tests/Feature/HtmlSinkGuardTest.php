<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Structural XSS guard: every JS source file that renders raw HTML via
 * dangerouslySetInnerHTML must also invoke a sanitizer (sanitizeHtml() —
 * the shared DOMPurify wrapper — or DOMPurify.sanitize() directly).
 *
 * Escaping is enforced at output by React everywhere else; this file-level
 * check exists so a new raw-HTML sink can't slip in unsanitized through
 * code review. If it fails, fix the call site — pass the markup through
 * sanitizeHtml() — rather than weakening this test.
 */
class HtmlSinkGuardTest extends TestCase
{
    public function test_dangerously_set_inner_html_always_routes_through_a_sanitizer(): void
    {
        $root = base_path('resources/js');
        $violations = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! in_array($file->getExtension(), ['js', 'jsx', 'ts', 'tsx'], true)) {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            if (! str_contains($source, 'dangerouslySetInnerHTML')) {
                continue;
            }

            $sanitized = str_contains($source, 'sanitizeHtml(')
                || str_contains($source, 'DOMPurify.sanitize(');

            if (! $sanitized) {
                $violations[] = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file->getPathname());
            }
        }

        $this->assertSame(
            [],
            $violations,
            "dangerouslySetInnerHTML used without sanitizeHtml()/DOMPurify.sanitize() in:\n - "
            . implode("\n - ", $violations)
        );
    }

    /**
     * Server-side counterpart: rich-text fields written through
     * HtmlSanitizer::clean() must actually reach it — guard the known
     * sinks so a refactor can't silently drop the clean() call.
     */
    public function test_weekly_plan_controllers_sanitize_rich_text_on_write(): void
    {
        foreach ([
            'app/Http/Controllers/HRMbot/WeeklyPlanController.php',
            'app/Http/Controllers/HRMbot/EmployeeWeeklyPlanController.php',
        ] as $path) {
            $source = file_get_contents(base_path($path));
            $this->assertStringContainsString(
                'HtmlSanitizer::clean(',
                $source,
                "{$path} writes rich-text day fields without HtmlSanitizer::clean()"
            );
        }
    }
}
