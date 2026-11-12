<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Fix SCRIPT_NAME when the root .htaccess rewrites to public/
// Without this, SCRIPT_NAME is /pay/public/index.php which breaks path info calculation
$_SERVER['SCRIPT_NAME'] = preg_replace('#/public/index\.php$#', '/index.php', $_SERVER['SCRIPT_NAME'] ?? '');

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Boot guard: a request that reaches Laravel without an APP_KEY dies deep in
// the framework (MissingAppKeyException while building EncryptCookies) and is
// logged twice per request. Handled up front:
//  - a stale bootstrap/cache/config.php baked while APP_KEY was unset keeps
//    env() permanently empty -> delete it so Laravel reloads .env;
//  - a real OS-level APP_KEY satisfies Laravel even when .env can't be read
//    (and a set-but-empty one poisons it — Dotenv never overrides);
//  - a missing/empty/mid-write .env is re-read briefly, then refused with a
//    retryable 503 instead of a 500 cascade.
$refuseBoot = function (string $reason): void {
    @file_put_contents(
        __DIR__.'/../storage/logs/laravel.log',
        '['.date('Y-m-d H:i:s')."] boot.ERROR: {$reason} -- request refused before Laravel boot.\n",
        FILE_APPEND | LOCK_EX
    );

    http_response_code(503);
    header('Content-Type: application/json');
    header('Retry-After: 2');
    echo json_encode(['message' => 'Application environment failed to load. Please retry.']);
    exit(1);
};

$cachedConfig = __DIR__.'/../bootstrap/cache/config.php';
$cacheUsable = false;

if (is_file($cachedConfig)) {
    try {
        $cached = include $cachedConfig;
    } catch (Throwable) {
        $cached = null;
    }

    if (empty($cached['app']['key'] ?? null)) {
        @unlink($cachedConfig); // stale/corrupt cache without a key — boot fresh

        if (is_file($cachedConfig)) {
            $refuseBoot('bootstrap/cache/config.php has no app.key and could not be removed — run php artisan config:clear');
        }
    } else {
        $cacheUsable = true; // cached config carries a key — .env isn't needed
    }
}

if (! $cacheUsable) {
    // Read the OS-level key from the per-request superglobal, never getenv():
    // under a threaded SAPI the process environment is shared across
    // concurrent requests, so getenv() can observe a value another request
    // planted a moment ago (and loses it when that request ends).
    $appKeyEnv = $_SERVER['APP_KEY'] ?? $_ENV['APP_KEY'] ?? false;

    if ($appKeyEnv !== false && trim((string) $appKeyEnv) === '') {
        // A set-but-empty OS-level APP_KEY beats .env (Dotenv is immutable) —
        // Laravel can never see a key until the env var is unset or filled.
        $refuseBoot('APP_KEY environment variable is set but empty — fix or unset it');
    }

    if ($appKeyEnv === false) {
        // No OS-level key — .env must supply it. Windows editors write
        // non-atomically (truncate-then-write), so an empty/unreadable read
        // is retried briefly before the request is refused.
        $envFile = __DIR__.'/../.env';
        $hasKey = false;

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $envContents = is_file($envFile) ? (string) @file_get_contents($envFile) : '';

            if (preg_match('/^APP_KEY\s*=\s*(\S+)/m', $envContents, $m)) {
                $hasKey = true;
                // Pre-seed the runtime environment with the parsed key. Dotenv
                // never overwrites existing vars, so when its own safeLoad()
                // catches .env mid-write an instant later, config('app.key')
                // still resolves — closing the window where the guard passed
                // but Laravel booted keyless (MissingAppKeyException bursts).
                $parsedKey = trim($m[1], " \t\"'");
                $_SERVER['APP_KEY'] = $_ENV['APP_KEY'] = $parsedKey;
                break;
            }

            usleep(50_000); // 50ms between attempts
        }

        if (! $hasKey) {
            $refuseBoot('.env missing, unreadable, or APP_KEY empty after retries');
        }
    }
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
