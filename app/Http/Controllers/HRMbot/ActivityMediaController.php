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

    public function index(Activity $activity): JsonResponse
    {
        $media = $activity->media()
            ->with('uploader')
            ->where('is_approved', true)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $media]);
    }

    public function store(Request $request, Activity $activity): JsonResponse
    {
        $validated = $request->validate([
            'file' => [
                'required', 'file', 'max:51200',
                Rule::when($request->input('media_type') === 'Image', ['mimes:jpg,jpeg,png,gif,webp']),
                Rule::when($request->input('media_type') === 'Video', ['mimes:mp4,m4v,mov,webm']),
                Rule::when($request->input('media_type') === 'Document', ['mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv']),
            ],
            'media_type' => ['required', Rule::in(['Image', 'Video', 'Document'])],
            'caption' => ['nullable', 'string', 'max:255'],
        ]);

        $path = $request->file('file')->store('activity-media', 'public');
        $url = Storage::disk('public')->url($path);

        try {
            $media = DB::transaction(function () use ($validated, $activity, $url) {
                $media = ActivityMedia::create([
                    'activity_id' => $activity->id,
                    'uploader_id' => Auth::id(),
                    'company_id' => $activity->company_id,
                    'branch_id' => $activity->branch_id,
                    'media_type' => $validated['media_type'],
                    'file_url' => $url,
                    'caption' => $validated['caption'] ?? null,
                    'is_approved' => true,
                ]);

                $this->awardPoints(Auth::id(), $activity, 5);
                $this->logAudit('uploaded', $media, null, $media->getAttributes());

                return $media;
            });
        } catch (\Throwable $e) {
            // Row rolled back — don't leave the file orphaned on disk.
            Storage::disk('public')->delete($path);
            throw $e;
        }

        return response()->json([
            'message' => 'Media uploaded successfully',
            'data' => $media->fresh(['uploader']),
        ], 201);
    }

    public function destroy(ActivityMedia $medium): JsonResponse
    {
        $path = str_replace('/storage/', '', parse_url($medium->file_url, PHP_URL_PATH));

        DB::transaction(function () use ($medium) {
            $oldValues = $medium->getAttributes();
            $medium->delete();
            $this->logAudit('deleted', null, $oldValues, null, basename($oldValues['file_url'] ?? ''),
                "Deleted media \"{$medium->caption}\" from activity #{$medium->activity_id}");
        });

        // File removal only after the row commit succeeded — a rolled-back
        // delete keeps its file.
        Storage::disk('public')->delete($path);

        return response()->json(['message' => 'Media deleted successfully']);
    }

    public function approve(ActivityMedia $medium): JsonResponse
    {
        DB::transaction(function () use ($medium) {
            $oldValues = $medium->getAttributes();
            $medium->update(['is_approved' => true]);
            $this->logAudit('approved', $medium, $oldValues, $medium->fresh()->getAttributes());
        });

        return response()->json([
            'message' => 'Media approved',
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
