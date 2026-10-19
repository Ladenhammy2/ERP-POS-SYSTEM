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
     * @return array<int, string>
     */
    public static function enabledNames(): array
    {
        return array_map(
            fn (array $module) => $module['name'],
            self::enabled()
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
