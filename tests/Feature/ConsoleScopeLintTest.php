<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * R4 — console/queue scope guardrail.
 *
 * BelongsToCompany's global scopes are intentionally inert when
 * runningInConsole() — every standalone worker (command / queued job)
 * therefore decides its own tenancy boundary. All existing workers either
 * pin company_id explicitly or operate per-row/per-platform. This lint
 * enforces that decision stays explicit for NEW code: any console or job
 * file that touches tenant data must either reference the company
 * column/entity or carry a `// scope-exempt: <reason>` marker a reviewer
 * can grep for. An unpinned new file fails the suite.
 *
 * HTTP-context files (controllers, services called under a request) are
 * out of scope — they inherit the request's session company.
 */
class ConsoleScopeLintTest extends TestCase
{
    /** Directories whose files execute outside request context. */
    private const CORE_WORKER_DIRS = ['app/Console', 'app/Jobs'];

    /** Per-module worker directories (checked inside every Modules/X/). */
    private const MODULE_WORKER_DIRS = ['Console', 'Jobs'];

    /** File "touches tenant data" when it talks to models or the DB directly. */
    private const TENANT_TOUCH_PATTERN =
        '/use\s+App\\\\Models\\\\|use\s+Modules\\\\[A-Za-z]+\\\\Models\\\\|DB::(?:table|select|statement|insert|update|delete)\b/';

    /** Company attribution declared: the column/entity named, or a marker. */
    private const SCOPE_DECLARED_PATTERN = '/company|scope-exempt/i';

    public function test_console_and_job_files_declare_tenant_scope_intent(): void
    {
        $files = [];

        foreach (self::CORE_WORKER_DIRS as $dir) {
            $files = array_merge($files, $this->phpFiles(base_path($dir)));
        }

        foreach (glob(base_path('Modules/*'), GLOB_ONLYDIR) ?: [] as $moduleDir) {
            foreach (self::MODULE_WORKER_DIRS as $workerDir) {
                $files = array_merge($files, $this->phpFiles($moduleDir . '/' . $workerDir));
            }
        }

        $violations = [];

        foreach ($files as $file) {
            $code = file_get_contents($file);
            if (! preg_match(self::TENANT_TOUCH_PATTERN, $code)) {
                continue; // no DB/model access — nothing to scope
            }
            if (! preg_match(self::SCOPE_DECLARED_PATTERN, $code)) {
                $violations[] = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file);
            }
        }

        $this->assertSame(
            [],
            $violations,
            "Console/job files touching tenant data must pin company_id or carry a `// scope-exempt:` marker:\n - "
                . implode("\n - ", $violations)
        );
    }

    /** @return string[] */
    private function phpFiles(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        foreach ($it as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        return $files;
    }
}
