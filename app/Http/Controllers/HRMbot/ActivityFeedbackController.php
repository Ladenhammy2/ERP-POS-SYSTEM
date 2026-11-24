<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AwardsActivityPoints;

use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityFeedback;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ActivityFeedbackController extends Controller
{
    use AwardsActivityPoints;

    public function index(Activity $activity): JsonResponse
    {
        $feedback = $activity->feedback()
            ->with('user')
            ->orderByDesc('submitted_at')
            ->get();

        $feedback->each->maskIfAnonymous();

        return response()->json(['data' => $feedback]);
    }

    public function store(Request $request, Activity $activity): JsonResponse
    {
        if ($activity->status !== 'Completed') {
            return response()->json(['message' => __('Feedback can only be submitted for completed activities.')], 422);
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comments' => ['nullable', 'string', 'max:2000'],
            'is_anonymous' => ['nullable', 'boolean'],
        ]);

        // One feedback per user — named or anonymous. Anonymity is stored
        // on the row and masked at serialization, not by losing user_id.
        $userId = Auth::id();

        $existing = $activity->feedback()->where('user_id', $userId)->first();
        if ($existing) {
            return response()->json(['message' => __('You have already submitted feedback for this activity.')], 422);
        }

        $feedback = DB::transaction(function () use ($activity, $userId, $validated) {
            $feedback = ActivityFeedback::create([
                'activity_id' => $activity->id,
                'user_id' => $userId,
                'company_id' => $activity->company_id,
                'branch_id' => $activity->branch_id,
                'rating' => $validated['rating'],
                'comments' => $validated['comments'] ?? null,
                'is_anonymous' => $validated['is_anonymous'] ?? false,
                'submitted_at' => now(),
            ]);

            $this->awardPoints($userId, $activity, 5, 'feedback');

            AuditLog::create([
                'company_id' => $activity->company_id ?? session('current_company_id'),
                'user_id' => $userId,
                'module' => 'activity',
                'action' => 'created',
                'subject_type' => 'ActivityFeedback',
                'subject_id' => $feedback->id,
                'subject_name' => $activity->title,
                'description' => "Submitted feedback for activity \"{$activity->title}\"",
                'new_values' => $feedback->getAttributes(),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $feedback;
        });

        return response()->json([
            'message' => __('Feedback submitted successfully'),
            'data' => $feedback->fresh(['user']),
        ], 201);
    }

    public function summary(Activity $activity): JsonResponse
    {
        $feedback = $activity->feedback;

        $distribution = [];
        for ($i = 1; $i <= 5; $i++) {
            $distribution[$i] = $feedback->where('rating', $i)->count();
        }

        return response()->json([
            'data' => [
                'total_responses' => $feedback->count(),
                'average_rating' => $feedback->count() > 0 ? round($feedback->avg('rating'), 2) : 0,
                'rating_distribution' => $distribution,
            ],
        ]);
    }
}
