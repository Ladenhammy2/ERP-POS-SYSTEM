<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\POSbot\Product;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * Scoped file gate for upload keys that used to live in the web root.
 *
 *   GET /api/media/{folder}/{file}
 *
 * Folders: product-images, logos, letterheads — nothing else resolves.
 * The owning model is located from the stored column value; a request
 * only serves when the user is a member of the owning company (or the
 * platform superadmin). Cross-tenant and missing files are both 404 —
 * existence is never revealed. Files still sitting in a legacy public
 * location are copied onto the private disk on first read (lazy
 * migration), so the endpoint works before and after
 * uploads:migrate-public runs.
 */
class MediaController extends Controller
{
    private const FOLDERS = ['product-images', 'logos', 'letterheads'];

    public function show(string $folder, string $file)
    {
        if (! in_array($folder, self::FOLDERS, true)
            || preg_match('/^[A-Za-z0-9._-]+$/', $file) !== 1
            || str_contains($file, '..')) {
            abort(404);
        }

        $ownerId = $this->owningCompanyId($folder, $file);
        if ($ownerId === null || ! $this->canAccess($ownerId)) {
            abort(404);
        }

        $key = $folder . '/' . $file;
        if (! Storage::disk('local')->exists($key) && ! $this->adoptLegacy($key, $ownerId)) {
            abort(404);
        }

        // Read the MIME from actual bytes — Storage::mimeType can resolve
        // by extension on some adapters, and these dirs may only ever
        // emit images anyway.
        $absolute = Storage::disk('local')->path($key);
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $absolute) ?: 'application/octet-stream';
        finfo_close($finfo);

        if (! str_starts_with($mime, 'image/')) {
            abort(404);
        }

        return Storage::disk('local')->response($key, null, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="' . $file . '"',
            // private = no shared/proxy caching of tenant files
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /**
     * Which company owns this file, from the column that references it —
     * the key alone never grants access.
     */
    private function owningCompanyId(string $folder, string $file): ?int
    {
        if ($folder === 'product-images') {
            return Product::withoutGlobalScopes()
                ->where('image', 'like', '%product-images%' . $file)
                ->get(['id', 'company_id', 'image'])
                ->first(fn ($p) => Product::localImageFilename($p->image) === $file)
                ?->company_id;
        }

        return Company::withoutGlobalScopes()
            ->where('logo_path', 'like', '%' . $folder . '/' . $file)
            ->orWhere('letterhead_path', 'like', '%' . $folder . '/' . $file)
            ->value('id');
    }

    private function canAccess(int $companyId): bool
    {
        $user = Auth::user();

        return $user->isSuperadmin()
            || $user->companies()->where('companies.id', $companyId)->exists();
    }

    /**
     * Transition helper — copy a file still sitting under the document
     * root or the legacy public disk onto the private disk, then remove
     * the public copy. Returns true when a file was found and adopted.
     */
    private function adoptLegacy(string $key, int $ownerId): bool
    {
        $bytes = null;
        if (is_file(public_path($key))) {
            $bytes = file_get_contents(public_path($key));
        } elseif (Storage::disk('public')->exists($key)) {
            $bytes = Storage::disk('public')->get($key);
        }

        if ($bytes === null || $bytes === false) {
            return false;
        }

        Storage::disk('local')->put($key, $bytes);
        // The adopted file joins the ledger — the migrate command and
        // adopt-on-read both produce fully-accounted private copies.
        \App\Support\StorageUsage::creditStored($ownerId, 'local', $key, strlen($bytes));

        // Consume the public copies — only the private one survives.
        if (is_file(public_path($key))) {
            @unlink(public_path($key));
        }
        Storage::disk('public')->delete($key);

        return true;
    }
}
