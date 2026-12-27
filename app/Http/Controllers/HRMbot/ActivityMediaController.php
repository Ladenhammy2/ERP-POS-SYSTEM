<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AwardsActivityPoints;

use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityMedia;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ActivityMediaController extends Controller
{
    use AwardsActivityPoints;

    public function index(Request $request, Activity $activity): JsonResponse
    {
        // ?include_pending=1 surfaces portal uploads awaiting moderation —
        // this endpoint is activities.manage-gated, so only reviewers see
        // them. The portal's own view filters client-side instead.
        $media = $activity->media()
            ->with('uploader:id,name')
            ->when(!$request->boolean('include_pending'), fn ($q) => $q->where('is_approved', true))
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $media]);
    }

    public function store(Request $request, Activity $activity): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file'],
            'media_type' => ['required', Rule::in(['Image', 'Video', 'Document'])],
            'caption' => ['nullable', 'string', 'max:255'],
        ]);

        // R3 — private storage; the file_url accessor resolves it to the
        // scoped /file endpoint. The row stores the raw local key.
        $path = \App\Support\SecureUpload::handle(
            $request->file('file'), 'media',
            ['media_type' => $validated['media_type'], 'field' => 'file', 'company_id' => $activity->company_id]
        )->storage_key;

        try {
            $media = DB::transaction(function () use ($validated, $activity, $path) {
                $media = ActivityMedia::create([
                    'activity_id' => $activity->id,
                    'uploader_id' => Auth::id(),
                    'company_id' => $activity->company_id,
                    'branch_id' => $activity->branch_id,
                    'media_type' => $validated['media_type'],
                    'file_url' => $path,
                    'caption' => $validated['caption'] ?? null,
                    'is_approved' => true,
                ]);

                $this->awardPoints(Auth::id(), $activity, 5, 'media');
                $this->logAudit('uploaded', $media, null, $media->getAttributes());

                return $media;
            });
        } catch (\Throwable $e) {
            // Row rolled back — don't leave the file orphaned on disk.
            \App\Support\StorageUsage::release('local', $path, $activity->company_id);
            throw $e;
        }

        return response()->json([
            'message' => __('Media uploaded successfully'),
            'data' => $media->fresh(['uploader']),
        ], 201);
    }

    /**
     * R3 — scoped file serve. The media row binds under its company/branch
     * scope (foreign ids 404 before a byte is read), then resolves the raw
     * stored key. Legacy `/storage/activity-media/…` values are migrated
     * to private storage on first fetch so the public URL stops working.
     */
    public function file(ActivityMedia $medium)
    {
        // Pending portal uploads aren't servable to anyone but the uploader
        // and activity managers — an unapproved file must not leak through
        // a direct URL.
        if (! $medium->is_approved
            && $medium->uploader_id !== Auth::id()
            && ! Auth::user()?->hasPermission('activities.manage')) {
            abort(404, __('File not found.'));
        }

        $key = $this->localMediaKey($medium);
        if (! $key || ! Storage::disk('local')->exists($key)) {
            abort(404, __('File not found.'));
        }

        return Storage::disk('local')->response($key, basename($key), [
            'Content-Type' => Storage::disk('local')->mimeType($key) ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    private function localMediaKey(ActivityMedia $medium): ?string
    {
        $stored = $medium->getRawOriginal('file_url');
        if (! $stored) {
            return null;
        }

        if (str_starts_with($stored, 'activity-media/')) {
            return $stored;
        }

        // Legacy shape: '/storage/activity-media/{hash}' (or a full URL).
        $publicKey = preg_replace('#^.*/storage/#', '', (string) parse_url($stored, PHP_URL_PATH));
        if (! $publicKey || ! str_starts_with($publicKey, 'activity-media/')
            || ! Storage::disk('public')->exists($publicKey)) {
            return null;
        }

        $newKey = 'activity-media/' . $medium->id . '-' . basename($publicKey);
        Storage::disk('local')->put($newKey, Storage::disk('public')->get($publicKey));
        \App\Support\StorageUsage::creditStored($medium->company_id, 'local', $newKey,
            (int) Storage::disk('local')->size($newKey));
        Storage::disk('public')->delete($publicKey);

        $medium->timestamps = false;
        $medium->forceFill(['file_url' => $newKey])->saveQuietly();
        $medium->timestamps = true;

        return $newKey;
    }

    public function destroy(ActivityMedia $medium): JsonResponse
    {
        // file_url's accessor returns the serving endpoint — the stored
        // raw value carries the actual storage key.
        $stored = $medium->getRawOriginal('file_url');
        $isLocal = $stored && str_starts_with($stored, 'activity-media/');
        $publicKey = $isLocal || ! $stored ? null
            : preg_replace('#^.*/storage/#', '', (string) parse_url($stored, PHP_URL_PATH));

        DB::transaction(function () use ($medium) {
            $oldValues = $medium->getAttributes();
            $medium->delete();
            $this->logAudit('deleted', null, $oldValues, null, basename($oldValues['file_url'] ?? ''),
                "Deleted media \"{$medium->caption}\" from activity #{$medium->activity_id}");
        });

        // File removal only after the row commit succeeded — a rolled-back
        // delete keeps its file.
        if ($isLocal) {
            \App\Support\StorageUsage::release('local', $stored, $medium->company_id);
        } elseif ($publicKey) {
            Storage::disk('public')->delete($publicKey);
        }

        return response()->json(['message' => __('Media deleted successfully')]);
    }

    public function approve(ActivityMedia $medium): JsonResponse
    {
        DB::transaction(function () use ($medium) {
            $oldValues = $medium->getAttributes();
            $medium->update(['is_approved' => true]);
            $this->logAudit('approved', $medium, $oldValues, $medium->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Media approved'),
            'data' => $medium->fresh(),
        ]);
    }

    private function logAudit(string $action, ?ActivityMedia $media, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $description = null): void
    {
        $name = $media?->caption ?? $subjectName;

        AuditLog::create([
            'company_id' => $media?->company_id ?? session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'activity_media',
            'action' => $action,
            'subject_type' => 'ActivityMedia',
            'subject_id' => $media?->id,
            'subject_name' => $name,
            'description' => $description ?? match ($action) {
                'uploaded' => "Uploaded media \"{$name}\" to activity #{$media?->activity_id}",
                'approved' => "Approved media \"{$name}\"",
                default => "{$action} activity media \"{$name}\"",
            },
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
