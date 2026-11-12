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
     * New uploads land under PREFIX.{company_id}/ so a stored path names
     * its owning tenant — legacy flat files (PREFIX.file) predate the
     * convention and stay valid via the reference check in
     * assertAccessible()/downloadAttachment().
     */
    public static function companyPrefix(int $companyId): string
    {
        return self::PREFIX.$companyId.'/';
    }

    /**
     * Validation rule fragment for `attachments.*` — accepts the bare
     * disk path or a legacy /storage/-prefixed variant, one filename
     * segment only, optionally under a {company_id}/ subdirectory.
     */
    public static function rule(): string
    {
        return 'regex:#^(?:/storage/)?'.preg_quote(self::PREFIX, '#').'(?:\d+/)?[A-Za-z0-9._-]+$#';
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

        if (! preg_match('#^'.preg_quote(self::PREFIX, '#').'(?:\d+/)?[A-Za-z0-9._-]+$#', $path)) {
            return null;
        }

        if (str_contains($path, '..') || basename($path) === '..') {
            return null;
        }

        return $path;
    }

    /**
     * 422 when any submitted path is not usable by this company. A path
     * is allowed iff it sits under the company's own upload prefix, or
     * is already referenced by a company-owned proposal/template (the
     * legacy flat-path and shared-template cases).
     */
    public static function assertAccessible(array $paths, int $companyId): void
    {
        $foreign = collect($paths)->reject(function (string $path) use ($companyId) {
            if (str_starts_with($path, self::companyPrefix($companyId))) {
                return true;
            }

            return \Illuminate\Support\Facades\DB::table('crm_proposals')
                    ->where('company_id', $companyId)
                    ->whereJsonContains('attachments', $path)->exists()
                || \Illuminate\Support\Facades\DB::table('crm_proposal_templates')
                    ->where('company_id', $companyId)
                    ->whereJsonContains('attachments', $path)->exists();
        })->values();

        if ($foreign->isNotEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'attachments' => 'Attachment is not accessible for this company.',
            ]);
        }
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
