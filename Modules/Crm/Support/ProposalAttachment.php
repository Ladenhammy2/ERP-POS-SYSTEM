<?php

namespace Modules\Crm\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Proposal attachment paths — the only values ever accepted in
 * `attachments` arrays on proposals/templates or in email payloads.
 *
 * Contract:
 *  - files live under self::PREFIX on the private (local) disk —
 *    nothing here is web-served; downloads go through the scoped
 *    controller endpoint, emails attach the disk file directly
 *  - stored paths are a single filename segment (Laravel's hashed
 *    store() names) — anything containing a directory hop or `..`
 *    is rejected so request payloads can never reference files
 *    outside the prefix (local-file disclosure)
 *  - legacy rows may still reference public-disk copies or carry
 *    a `/storage/` url prefix; normalize() maps both onto the bare
 *    disk path and disk() falls back to 'public' for reads
 */
class ProposalAttachment
{
    public const PREFIX = 'crm/proposal-attachments/';

    public const STORE_DISK = 'local';

    /**
     * Validation rule fragment for `attachments.*` — accepts the bare
     * disk path or a legacy /storage/-prefixed variant, one filename
     * segment only.
     */
    public static function rule(): string
    {
        return 'regex:#^(?:/storage/)?'.preg_quote(self::PREFIX, '#').'[A-Za-z0-9._-]+$#';
    }

    /**
     * Normalize a stored/request attachment value to a disk path under
     * PREFIX, or null when the value is invalid or traverses elsewhere.
     */
    public static function normalize(?string $path): ?string
    {
        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        $path = str_replace('\\', '/', trim($path));
        // Drop a full URL or /storage|storage url prefix.
        $path = preg_replace('#^https?://[^/]+#i', '', $path);
        $path = preg_replace('#^(?:/storage/|storage/|/)+#', '', $path);

        if (! preg_match('#^'.preg_quote(self::PREFIX, '#').'[A-Za-z0-9._-]+$#', $path)) {
            return null;
        }

        if (str_contains($path, '..') || basename($path) === '..') {
            return null;
        }

        return $path;
    }

    /**
     * The disk a normalized path actually exists on — private first,
     * then the legacy public location — or null when absent.
     */
    public static function disk(string $normalized): ?string
    {
        if (Storage::disk(self::STORE_DISK)->exists($normalized)) {
            return self::STORE_DISK;
        }

        if (Storage::disk('public')->exists($normalized)) {
            return 'public';
        }

        return null;
    }
}
