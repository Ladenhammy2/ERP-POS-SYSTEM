<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;

use App\Models\HRMbot\ActivityBadge;
use App\Models\HRMbot\ActivityUserBadge;
use App\Models\HRMbot\ActivityUserPoint;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityParticipant;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use App\Support\TableParams;

class ActivityBadgeController extends Controller
{
    use SortsTable, ExportsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = ActivityBadge::withCount('userBadges');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'name' => 'name',
            'user_badges_count' => 'user_badges_count',
            'created_at' => 'created_at',
        ], 'name');

        if ($response = $this->exportTable($request, clone $query, 'activity_badges', [
            ['key' => 'name', 'label' => __('Name'), 'accessor' => fn ($row) => $row->name],
            ['key' => 'description', 'label' => __('Description'), 'accessor' => fn ($row) => $row->description],
            ['key' => 'user_badges_count', 'label' => __('Awarded'), 'accessor' => fn ($row) => $row->user_badges_count ?? 0],
        ])) {
            return $response;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
    }

    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $limit = min(max((int) $request->input('limit', 30), 1), 100);

        $badges = ActivityBadge::query()
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name', 'description', 'icon']);

        return response()->json(['data' => $badges]);
    }

    public function show(ActivityBadge $activityBadge): JsonResponse
    {
        $activityBadge->loadCount('userBadges');

        return response()->json(['data' => $activityBadge]);
    }

    public function store(Request $request): JsonResponse
    {
        // Badges are the company's award catalog — restricted holders read
        // and award but never define them.
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon' => ['nullable', 'string', 'max:100'],
            'criteria' => ['nullable', 'array', 'max:50'],
        ]);

        $badge = DB::transaction(function () use ($validated) {
            $badge = ActivityBadge::create(array_merge($validated, [
                'branch_id' => null,
            ]));
            $this->logAudit('created', $badge, null, $badge->getAttributes());
            return $badge;
        });

        return response()->json([
            'message' => __('Badge created successfully'),
            'data' => $badge,
        ], 201);
    }

    public function update(Request $request, ActivityBadge $activityBadge): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon' => ['nullable', 'string', 'max:100'],
            'criteria' => ['nullable', 'array', 'max:50'],
        ]);

        DB::transaction(function () use ($validated, $activityBadge) {
            $oldValues = $activityBadge->getAttributes();
            $activityBadge->update($validated);
            $this->logAudit('updated', $activityBadge, $oldValues, $activityBadge->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Badge updated successfully'),
            'data' => $activityBadge->fresh(),
        ]);
    }

    public function destroy(ActivityBadge $activityBadge): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        DB::transaction(function () use ($activityBadge) {
            $oldValues = $activityBadge->getAttributes();
            $activityBadge->delete();
            $this->logAudit('deleted', null, $oldValues, null, $activityBadge->name,
                "Deleted activity badge \"{$activityBadge->name}\"");
        });

        return response()->json(['message' => __('Badge deleted successfully')]);
    }

    public function award(Request $request, Activity $activity): JsonResponse
    {
        $validated = $request->validate([
            'badge_id' => ['required', \App\Support\TenantRule::existsForBranch('activity_badges')],
            'user_ids' => ['nullable', 'array', 'max:2000'],
            'user_ids.*' => [\App\Support\TenantRule::companyUser()],
            'engagement_points' => ['nullable', 'integer', 'min:0'],
        ]);

        $badge = ActivityBadge::findOrFail($validated['badge_id']);
        $points = $validated['engagement_points'] ?? 0;

        $userIds = $validated['user_ids'] ?? $activity->participants()
            ->where('attendance_status', 'Present')
            ->pluck('user_id')
            ->toArray();

        if (empty($userIds)) {
            return response()->json(['message' => __('No eligible participants to award.')], 422);
        }

        $awarded = DB::transaction(function () use ($userIds, $badge, $activity, $points) {
            $awarded = 0;
            foreach ($userIds as $userId) {
                $exists = ActivityUserBadge::where('user_id', $userId)
                    ->where('badge_id', $badge->id)
                    ->where('activity_id', $activity->id)
                    ->exists();

                if ($exists) {
                    continue;
                }

                ActivityUserBadge::create([
                    'user_id' => $userId,
                    'activity_id' => $activity->id,
                    'badge_id' => $badge->id,
                    'company_id' => $activity->company_id,
                    'branch_id' => $activity->branch_id,
                    'engagement_points' => $points,
                    'awarded_at' => now(),
                    'certificate_url' => null,
                ]);

                $awarded++;
            }

            AuditLog::create([
                'company_id' => $activity->company_id ?? session('current_company_id'),
                'user_id' => Auth::id(),
                'module' => 'activity_badge',
                'action' => 'awarded',
                'subject_type' => 'ActivityBadge',
                'subject_id' => $badge->id,
                'subject_name' => $badge->name,
                'description' => "Awarded badge \"{$badge->name}\" to {$awarded} participant(s) of \"{$activity->title}\"",
                'new_values' => [
                    'activity_id' => $activity->id,
                    'awarded_count' => $awarded,
                    'engagement_points' => $points,
                ],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $awarded;
        });

        return response()->json([
            'message' => __('Badge awarded to :p1 participant(s).', ['p1' => $awarded]),
            'awarded_count' => $awarded,
        ]);
    }

    public function myBadges(): JsonResponse
    {
        $userId = Auth::id();

        $userBadges = ActivityUserBadge::with(['badge', 'activity'])
            ->where('user_id', $userId)
            ->orderByDesc('awarded_at')
            ->get();

        // Total = badge-award bonus points + the per-activity engagement
        // wallet that awardPoints writes to.
        $totalPoints = $userBadges->sum('engagement_points')
            + ActivityUserPoint::where('user_id', $userId)->sum('points');

        return response()->json([
            'data' => [
                'badges' => $userBadges,
                'total_points' => $totalPoints,
                'badge_count' => $userBadges->unique('badge_id')->count(),
            ],
        ]);
    }

    private function logAudit(string $action, ?ActivityBadge $badge, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $description = null): void
    {
        $name = $badge?->name ?? $subjectName;

        AuditLog::create([
            'company_id' => $badge?->company_id ?? session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'activity_badge',
            'action' => $action,
            'subject_type' => 'ActivityBadge',
            'subject_id' => $badge?->id,
            'subject_name' => $name,
            'description' => $description ?? match ($action) {
                'created' => "Created activity badge \"{$name}\"",
                'updated' => "Updated activity badge \"{$name}\"",
                default => "{$action} activity badge \"{$name}\"",
            },
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
