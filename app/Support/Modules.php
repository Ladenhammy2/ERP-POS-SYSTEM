<?php

namespace App\Support;

/**
 * Discovers plug-and-play modules under Modules/.
 *
 * Each module ships a module.json:
 *   { "name": "Accounting", "providers": ["Modules\\Accounting\\Providers\\AccountingServiceProvider"] }
 *
 * A module boots only when modules_statuses.json maps its name to a truthy
 * value. Removing a module's folder — or flipping its status to false —
 * unregisters its routes, views, migrations and bindings with no core edits.
 */
class Modules
{
    /**
     * Always-installed core features that behave like modules for
     * subscription-package gating. They are not plug-ins under Modules/
     * (no module.json, no provider to boot) but they appear in the
     * enabled-names and manifest lists so a package's `enabled_modules`
     * allowlist can include or exclude them per company — and
     * `filterEnabled` can strip them the same way it strips plug-ins.
     *
     * @var array<string, array<string, mixed>>
     */
    public const CORE_MODULES = [
        'HRM' => [
            'title' => 'HRM & Payroll',
            'alias' => 'hrm',
            'version' => null,
            'description' => 'Employees, payroll, attendance, leave, documents and planning.',
        ],
    ];

    /**
     * Manifest data for every enabled module present on disk.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function enabled(): array
    {
        $modulesPath = base_path('Modules');
        if (! is_dir($modulesPath)) {
            return [];
        }

        $statuses = self::statuses();
        $modules = [];

        foreach (glob($modulesPath.'/*/module.json') ?: [] as $manifest) {
            $config = json_decode((string) file_get_contents($manifest), true);
            if (! is_array($config)) {
                continue;
            }

            $name = $config['name'] ?? basename(dirname($manifest));
            if (empty($statuses[$name])) {
                continue;
            }

            $config['name'] = $name;
            $config['path'] = dirname($manifest);
            $modules[] = $config;
        }

        return $modules;
    }

    /**
     * Enabled plug-in names plus the always-on core features (HRM) that
     * packages may allowlist. Core names are always present globally —
     * per-company restriction happens in `filterEnabled`, not here.
     *
     * @return array<int, string>
     */
    public static function enabledNames(): array
    {
        return array_values(array_unique(array_merge(
            array_map(fn (array $module) => $module['name'], self::enabled()),
            array_keys(self::CORE_MODULES)
        )));
    }

    /**
     * Manifest-shaped entries for CORE_MODULES — same keys
     * ModuleController::manifests() emits for plug-ins.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function coreManifests(): array
    {
        return collect(self::CORE_MODULES)
            ->map(fn (array $config, string $name) => [
                'name' => $name,
                'title' => $config['title'] ?? $name,
                'alias' => $config['alias'] ?? null,
                'version' => $config['version'] ?? null,
                'description' => $config['description'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * Enabled names after subscription-package filtering for a company —
     * the uncached half of `cachedEnabledNamesFor` and ModuleController.
     *
     * @return array<int, string>
     */
    public static function enabledNamesFor(?int $companyId): array
    {
        $names = self::enabledNames();

        if (app()->bound('superadmin.gating')) {
            $names = app('superadmin.gating')->filterEnabled($names, $companyId);
        }

        return $names;
    }

    /**
     * 5-minute-cached enabledNamesFor — the `modules:enabled:{id}` key is
     * the one Superadmin's package assignment/update flows bust.
     *
     * @return array<int, string>
     */
    public static function cachedEnabledNamesFor(?int $companyId): array
    {
        return \Illuminate\Support\Facades\Cache::remember(
            'modules:enabled:'.($companyId ?? 'none'),
            now()->addMinutes(5),
            fn () => self::enabledNamesFor($companyId)
        );
    }

    public static function isEnabled(string $name): bool
    {
        return in_array($name, self::enabledNames(), true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function statuses(): array
    {
        $file = base_path('modules_statuses.json');
        if (! is_file($file)) {
            return [];
        }

        return json_decode((string) file_get_contents($file), true) ?: [];
    }
}
