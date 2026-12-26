<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Support\Facades\Storage;

/**
 * Single resolver for company branding assets (logo / letterhead).
 *
 * Canonical home since the upload-containment migration: the local
 * (private) disk under `logos/` and `letterheads/`. Two legacy layouts
 * are still readable so installs work between deploy and
 * `uploads:migrate-public` — `public/{folder}` (document root) and
 * `storage/app/public/{folder}` (public disk). Stored values may be a
 * bare key, a `/storage/`-prefixed path, or a full any-host URL; all
 * normalize to `{folder}/{file}`.
 */
final class CompanyBranding
{
    public const FOLDERS = ['logos', 'letterheads'];

    /**
     * The four-key branding bundle the PDF controllers embed:
     * [logoBase64, logoMime, letterheadBase64, letterheadMime].
     */
    public static function resolve(?Company $company): array
    {
        $logoBase64 = null;
        $logoMime = 'image/png';
        $letterheadBase64 = null;
        $letterheadMime = 'image/png';

        if ($company) {
            [$logoBase64, $logoMime] = self::asset(
                $company->getAttributes()['logo_path'] ?? null, 'logos', $logoMime,
            );
            [$letterheadBase64, $letterheadMime] = self::asset(
                $company->getAttributes()['letterhead_path'] ?? null, 'letterheads', $letterheadMime,
            );
        }

        return [
            'logoBase64' => $logoBase64, 'logoMime' => $logoMime,
            'letterheadBase64' => $letterheadBase64, 'letterheadMime' => $letterheadMime,
        ];
    }

    /**
     * Read one branding asset as [base64|null, mime]. Resolution order:
     * private disk → document root (legacy) → public disk (legacy).
     */
    public static function asset(?string $rawPath, string $folder, string $defaultMime): array
    {
        $path = self::absolutePath($rawPath, $folder);
        if ($path === null) {
            return [null, $defaultMime];
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = finfo_file($finfo, $path);
        finfo_close($finfo);

        return [base64_encode(file_get_contents($path)), $detectedMime ?: $defaultMime];
    }

    /**
     * Absolute filesystem path for a stored branding value, or null.
     */
    public static function absolutePath(?string $rawPath, string $folder): ?string
    {
        $relative = self::key($rawPath, $folder);
        if ($relative === null) {
            return null;
        }

        if (Storage::disk('local')->exists($relative)) {
            return Storage::disk('local')->path($relative);
        }

        foreach ([public_path($relative), storage_path('app/public/' . $relative)] as $legacy) {
            if (is_file($legacy)) {
                return $legacy;
            }
        }

        return null;
    }

    /**
     * Normalize any stored branding value to `{folder}/{file}` — bare
     * key, /storage/-prefixed path, or full URL — or null when the value
     * doesn't resolve inside the expected folder (never guess a path:
     * traversal stays impossible because only the basename survives).
     */
    public static function key(?string $rawPath, string $folder): ?string
    {
        if (! $rawPath) {
            return null;
        }

        $path = (string) $rawPath;
        if (str_starts_with($path, '//')) {
            $path = 'https:' . $path;
        }
        if (filter_var($path, FILTER_VALIDATE_URL)) {
            $path = parse_url($path, PHP_URL_PATH) ?: $path;
        }

        if (preg_match('#(?:^|/)(?:storage/)?' . preg_quote($folder, '#') . '/([^/]+)$#', $path, $m)) {
            return $folder . '/' . $m[1];
        }

        return null;
    }

    /**
     * Delete a stored branding file from every location it could occupy
     * (private first, then both legacy homes). Stored keys are always
     * `{folder}/{file}` with a one-segment name — no traversal.
     * Returns the freed bytes on the PRIVATE disk — the surface the
     * storage counter accounts for (legacy copies were never credited).
     */
    public static function delete(?string $rawPath, string $folder): int
    {
        $relative = self::key($rawPath, $folder);
        if ($relative === null) {
            return 0;
        }

        $freed = Storage::disk('local')->exists($relative)
            ? (int) Storage::disk('local')->size($relative)
            : 0;

        Storage::disk('local')->delete($relative);
        if (is_file(public_path($relative))) {
            @unlink(public_path($relative));
        }
        Storage::disk('public')->delete($relative);

        // Drop the ledger row too — delete() bypasses StorageUsage::release
        // because it spans three locations; the caller debits the counter.
        \Illuminate\Support\Facades\DB::table('storage_files')
            ->where('disk', 'local')->where('path', $relative)->delete();

        return $freed;
    }
}
