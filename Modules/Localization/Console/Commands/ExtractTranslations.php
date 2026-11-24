<?php

namespace Modules\Localization\Console\Commands;

use Illuminate\Console\Command;

/**
 * Harvests t('…') / __('…') / translate('…') string literals across the
 * frontend and backend into Resources/locales/en.json (the dictionary
 * skeleton — English-as-key). --missing=ar reports keys still
 * untranslated in a locale file; --fill=ar copies missing keys in with
 * the English source so translators can edit in place.
 */
class ExtractTranslations extends Command
{
    protected $signature = 'lang:extract {--missing= : Report keys absent from the given locale file}
                            {--fill= : Copy missing keys into the given locale file (English placeholder)}
                            {--write : Write en.json (without it this is a dry-run report)}';

    protected $description = 'Extract t()/__() string literals into the localization dictionaries';

    private const SCAN_DIRS = [
        'resources/js' => ['js', 'jsx'],
        'app' => ['php'],
        'Modules' => ['php', 'js', 'jsx'],
        'routes' => ['php'],
    ];

    // Each call form needs both quote styles — a naive `[^'"]` stops at
    // the first embedded quote ("Don't" → "Don") and misses apostrophe-
    // bearing strings quoted the other way.
    private const PATTERNS = [
        '/\bt\(\s*\'((?:[^\'\\\\]|\\\\.){1,200})\'/',
        '/\bt\(\s*"((?:[^"\\\\]|\\\\.){1,200})"/',
        '/\b__\(\s*\'((?:[^\'\\\\]|\\\\.){1,200})\'/',
        '/\b__\(\s*"((?:[^"\\\\]|\\\\.){1,200})"/',
        '/\btrans\(\s*\'((?:[^\'\\\\]|\\\\.){1,200})\'/',
        '/\btrans\(\s*"((?:[^"\\\\]|\\\\.){1,200})"/',
        '/\btranslate\(\s*\'((?:[^\'\\\\]|\\\\.){1,200})\'/',
        '/\btranslate\(\s*"((?:[^"\\\\]|\\\\.){1,200})"/',
    ];

    public function handle(): int
    {
        $base = base_path();
        $keys = [];

        foreach (self::SCAN_DIRS as $dir => $extensions) {
            $root = $base.'/'.$dir;
            if (! is_dir($root)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (! in_array(strtolower($file->getExtension()), $extensions, true)) {
                    continue;
                }
                $contents = (string) file_get_contents($file->getPathname());
                foreach (self::PATTERNS as $pattern) {
                    if (preg_match_all($pattern, $contents, $m)) {
                        foreach ($m[1] as $key) {
                            // Source escapes (\', \u2019) — the runtime
                            // string is the unescaped form the dictionary
                            // keys on.
                            $key = $this->unescapeJsString($key);
                            if (str_contains($key, "\n") === false) {
                                $keys[$key] = $key;
                            }
                        }
                    }
                }
            }
        }

        ksort($keys);
        $this->info(count($keys).' translatable strings found.');

        $enPath = __DIR__.'/../../Resources/locales/en.json';
        if ($this->option('write')) {
            $existing = is_file($enPath)
                ? (json_decode((string) file_get_contents($enPath), true) ?: [])
                : [];
            // Keep values a translator filled in — new keys self-map.
            $merged = $keys + $existing;
            ksort($merged);
            file_put_contents(
                $enPath,
                json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n"
            );
            $this->info('en.json regenerated ('.count($merged).' keys).');
        }

        if ($locale = $this->option('missing')) {
            $path = __DIR__."/../../Resources/locales/{$locale}.json";
            $translated = is_file($path)
                ? (json_decode((string) file_get_contents($path), true) ?: [])
                : [];
            $missing = array_diff_key($keys, array_filter($translated, fn ($v) => trim((string) $v) !== ''));

            if ($fill = $this->option('fill')) {
                $fillPath = __DIR__."/../../Resources/locales/{$fill}.json";
                $target = is_file($fillPath)
                    ? (json_decode((string) file_get_contents($fillPath), true) ?: [])
                    : [];
                foreach (array_keys($missing) as $key) {
                    $target[$key] ??= $key;
                }
                ksort($target);
                file_put_contents(
                    $fillPath,
                    json_encode($target, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n"
                );
                $this->info("Filled ".count($missing)." placeholders into {$fill}.json.");
            } else {
                $this->info(count($missing)." keys missing from {$locale}.json:");
                foreach (array_slice(array_keys($missing), 0, 200) as $key) {
                    $this->line("  - {$key}");
                }
                if (count($missing) > 200) {
                    $this->line('  …and '.(count($missing) - 200).' more.');
                }
            }
        }

        return self::SUCCESS;
    }

    /**
     * Decode JS/PHP single-string escapes to the runtime string:
     * \' \" \\ \/ \n \t \r \xHH \u{HHHH} \uHHHH.
     */
    private function unescapeJsString(string $key): string
    {
        $key = preg_replace_callback(
            '/\\\\u\{([0-9a-fA-F]{1,6})\}|\\\\u([0-9a-fA-F]{4})|\\\\x([0-9a-fA-F]{2})/',
            fn ($m) => html_entity_decode(
                '&#x'.(($m[1] ?? '') !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : $m[3])).';',
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            ),
            $key
        );

        return str_replace(
            ["\\'", '\\"', '\\\\', '\\/', '\\n', '\\t', '\\r'],
            ["'", '"', '\\', '/', "\n", "\t", "\r"],
            $key
        );
    }
}
