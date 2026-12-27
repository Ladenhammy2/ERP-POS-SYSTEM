<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Concerns\AwardsActivityPoints;

use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityParticipant;
use App\Models\HRMbot\Department;
use App\Models\HRMbot\AuditLog;
use App\Models\User;
use App\Notifications\ActivityPublishedNotification;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

use App\Support\TableParams;

class ActivityController extends Controller
{
    use SortsTable, ExportsTable, AwardsActivityPoints;

    private const CATEGORIES = ['TeamBuilding', 'Wellness', 'CSR', 'Social', 'Workshop', 'Training'];
    private const LOCATION_TYPES = ['InPerson', 'Virtual', 'Hybrid'];
    private const STATUSES = ['Draft', 'Published', 'Ongoing', 'Completed', 'Cancelled'];

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);
        $query = Activity::with(['organizer', 'creator', 'updater', 'participants']);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('venue_address_or_link', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('location_type')) {
            $query->where('location_type', $request->location_type);
        }

        if ($request->filled('organizer_user_id')) {
            $query->where('organizer_user_id', $request->organizer_user_id);
        }

        if ($request->filled('from')) {
            $query->whereDate('start_datetime', '>=', $request->from);
        }

        if ($request->filled('to')) {
            $query->whereDate('start_datetime', '<=', $request->to);
        }
        if ($request->filled('view')) {
            $now = now();
            match ($request->view) {
                'upcoming' => $query->where('start_datetime', '>=', $now)->whereIn('status', ['Published', 'Draft']),
                'ongoing' => $query->where(function ($q) use ($now) {
                    $q->where('status', 'Ongoing')
                        ->orWhere(function ($published) use ($now) {
                            $published->where('status', 'Published')
                                ->where('start_datetime', '<=', $now)
                                ->where('end_datetime', '>=', $now);
                        });
                }),
                'completed' => $query->where('status', 'Completed'),
                'cancelled' => $query->where('status', 'Cancelled'),
                'draft' => $query->where('status', 'Draft'),
                default => null,
            };
        }

        $this->applySort($query, $request, [
            'title' => 'title',
            'category' => 'category',
            'start_datetime' => 'start_datetime',
            'end_datetime' => 'end_datetime',
            'location_type' => 'location_type',
            'status' => 'status',
            'created_at' => 'created_at',
        ], 'start_datetime', 'desc');

        if ($response = $this->exportTable($request, clone $query, 'activities', [
            ['key' => 'title', 'label' => __('Title'), 'accessor' => fn ($row) => $row->title],
            ['key' => 'category', 'label' => __('Category'), 'accessor' => fn ($row) => $row->category],
            ['key' => 'start_datetime', 'label' => __('Start'), 'accessor' => fn ($row) => $row->start_datetime?->format('Y-m-d H:i')],
            ['key' => 'end_datetime', 'label' => 'End', 'accessor' => fn ($row) => $row->end_datetime?->format('Y-m-d H:i')],
            ['key' => 'location_type', 'label' => __('Location Type'), 'accessor' => fn ($row) => $row->location_type],
            ['key' => 'participants', 'label' => __('Participants'), 'accessor' => fn ($row) => $row->participants->where('rsvp_status', 'Attending')->count()],
            ['key' => 'status', 'label' => __('Status'), 'accessor' => fn ($row) => $row->status],
        ])) {
            return $response;
        }

        $activities = $query->paginate(TableParams::perPage($request, 25));
        $countsBase = Activity::query();
        $now = now();

        return response()->json($activities->toArray() + [
            'counts' => [
                'all' => (clone $countsBase)->count(),
                'upcoming' => (clone $countsBase)->where('start_datetime', '>=', $now)->whereIn('status', ['Published', 'Draft'])->count(),
                'ongoing' => (clone $countsBase)->where('status', 'Ongoing')->count(),
                'completed' => (clone $countsBase)->where('status', 'Completed')->count(),
                'cancelled' => (clone $countsBase)->where('status', 'Cancelled')->count(),
                'draft' => (clone $countsBase)->where('status', 'Draft')->count(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateActivity($request);

        $activity = DB::transaction(function () use ($validated) {
            $activity = Activity::create(array_merge($validated, [
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
                // Company-social row — targeting lives in target_audience,
                // never a branch stamp (SCOPE-001). Explicit NULL keeps the
                // creating-hook auto-fill from pinning the session branch.
                'branch_id' => null,
            ]));

            $this->logAudit('created', $activity, null, $activity->getAttributes());

            return $activity;
        });

        $activity->load(['organizer', 'creator', 'updater']);

        return response()->json([
            'message' => __('Activity created successfully'),
            'data' => $activity,
        ], 201);
    }

    public function show(Activity $activity): JsonResponse
    {
        $activity->load([
            'organizer', 'creator', 'updater',
            'participants.user', 'media.uploader', 'feedback.user',
        ]);

        // Resolve stored department ids → names so the View page renders
        // the audience without a second lookup.
        $departmentIds = array_filter($activity->target_audience['departments'] ?? []);
        $activity->target_departments = empty($departmentIds)
            ? []
            : Department::whereIn('id', $departmentIds)->pluck('name')->all();

        $activity->feedback->each->maskIfAnonymous();

        $this->logAudit('viewed', $activity);

        return response()->json(['data' => $activity]);
    }

    public function update(Request $request, Activity $activity): JsonResponse
    {
        $validated = $this->validateActivity($request, $activity);

        $oldCapacity = $activity->max_capacity;

        DB::transaction(function () use ($activity, $validated) {
            $oldValues = $activity->getAttributes();

            $activity->update(array_merge($validated, [
                'updated_by' => Auth::id(),
            ]));

            $this->logAudit('updated', $activity, $oldValues, $activity->fresh()->getAttributes());
        });

        // A capacity raise frees seats no RSVP flip can see — backfill the
        // waitlist post-commit until full or the queue empties.
        if ($activity->max_capacity
            && (!$oldCapacity || $activity->max_capacity > $oldCapacity)
            && in_array($activity->status, ['Published', 'Ongoing'], true)) {
            while ($promoted = $activity->promoteNextWaitlisted()) {
                $promoted->user?->notify(new ActivityPublishedNotification(
                    $activity,
                    ticketHash: $promoted->ticket_hash,
                    promoted: true,
                ));
            }
        }

        $activity->load(['organizer', 'creator', 'updater']);

        return response()->json([
            'message' => __('Activity updated successfully'),
            'data' => $activity->fresh(['organizer', 'creator', 'updater']),
        ]);
    }

    public function destroy(Activity $activity): JsonResponse
    {
        // Media rows cascade-delete with the activity but their files live
        // on the private disk — collect the raw keys now (the file_url
        // accessor returns the serving endpoint, not a path), unlink
        // post-commit so a rolled-back delete can't orphan files.
        $localKeys = [];
        $publicKeys = [];
        foreach ($activity->media()->get() as $medium) {
            $stored = $medium->getRawOriginal('file_url');
            if (! $stored) {
                continue;
            }
            if (str_starts_with($stored, 'activity-media/')) {
                $localKeys[] = $stored;
            } else {
                $key = preg_replace('#^.*/storage/#', '', (string) parse_url($stored, PHP_URL_PATH));
                if ($key) {
                    $publicKeys[] = $key;
                }
            }
        }

        DB::transaction(function () use ($activity) {
            $oldValues = $activity->getAttributes();
            $activityTitle = $activity->title;

            $activity->delete();

            $this->logAudit('deleted', null, $oldValues, null, $activityTitle);
        });

        if ($localKeys) {
            // release() unlinks + drops the ledger row + debits the usage
            // counter — a raw Storage::delete would leave stale rows and
            // inflated used_bytes until the nightly reconcile repairs it.
            foreach ($localKeys as $key) {
                \App\Support\StorageUsage::release('local', $key, $activity->company_id);
            }
        }
        if ($publicKeys) {
            Storage::disk('public')->delete($publicKeys);
        }

        return response()->json([
            'message' => __('Activity deleted successfully'),
        ]);
    }

    public function publish(Activity $activity): JsonResponse
    {
        if ($activity->status !== 'Draft') {
            return response()->json(['message' => __('Only draft activities can be published.')], 422);
        }

        $recipients = DB::transaction(function () use ($activity) {
            $oldValues = $activity->getAttributes();

            $activity->update(['status' => 'Published']);

            $recipients = $this->createAudienceParticipants($activity);

            $this->logAudit('updated', $activity, $oldValues, $activity->fresh()->getAttributes(), null, 'Published activity');

            return $recipients;
        });

        foreach ($recipients as $participant) {
            $participant->user->notify(new ActivityPublishedNotification($activity, ticketHash: $participant->ticket_hash));
        }

        return response()->json([
            'message' => __('Activity published successfully'),
            'data' => $activity->fresh(),
        ]);
    }

    public function cancel(Activity $activity): JsonResponse
    {
        if (in_array($activity->status, ['Completed', 'Cancelled'])) {
            return response()->json(['message' => __('Cannot cancel a completed or already cancelled activity.')], 422);
        }

        DB::transaction(function () use ($activity) {
            $oldValues = $activity->getAttributes();

            $activity->update(['status' => 'Cancelled']);

            $this->logAudit('updated', $activity, $oldValues, $activity->fresh()->getAttributes(), null, 'Cancelled activity');
        });

        return response()->json([
            'message' => __('Activity cancelled successfully'),
            'data' => $activity->fresh(),
        ]);
    }

    public function checkIn(Request $request, Activity $activity): JsonResponse
    {
        $validated = $request->validate([
            'ticket_hash' => ['required', 'string', 'max:128'],
        ]);

        $participant = $activity->participants()
            ->where('ticket_hash', $validated['ticket_hash'])
            ->first();

        if (!$participant) {
            return response()->json(['message' => __('Invalid ticket for this activity.')], 404);
        }

        if ($participant->attendance_status === 'Present') {
            return response()->json(['message' => __('Already checked in.')], 422);
        }

        DB::transaction(function () use ($participant, $activity) {
            $oldValues = $participant->getAttributes();
            $participant->update([
                'attendance_status' => 'Present',
                'check_in_time' => now(),
            ]);

            $this->awardPoints($participant->user_id, $activity, 20, 'check_in');
            $this->logAudit('updated', $activity, $oldValues, $participant->fresh()->getAttributes(),
                $participant->user?->name,
                "Checked in \"{$participant->user?->name}\" for \"{$activity->title}\" (QR)");
        });

        return response()->json([
            'message' => __('Check-in successful'),
            'data' => $participant->fresh(['user']),
        ]);
    }

    public function manualCheckIn(Request $request, Activity $activity): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', \App\Support\TenantRule::companyUser()],
        ]);

        $participant = $activity->participants()
            ->where('user_id', $validated['user_id'])
            ->first();

        if (!$participant) {
            return response()->json(['message' => __('Participant not found for this activity.')], 404);
        }

        if ($participant->attendance_status === 'Present') {
            return response()->json(['message' => __('Already checked in.')], 422);
        }

        DB::transaction(function () use ($participant, $activity) {
            $oldValues = $participant->getAttributes();
            $participant->update([
                'attendance_status' => 'Present',
                'check_in_time' => now(),
            ]);

            $this->awardPoints($participant->user_id, $activity, 20, 'check_in');
            $this->logAudit('updated', $activity, $oldValues, $participant->fresh()->getAttributes(),
                $participant->user?->name,
                "Manually checked in \"{$participant->user?->name}\" for \"{$activity->title}\"");
        });

        return response()->json([
            'message' => __('Manual check-in successful'),
            'data' => $participant->fresh(['user']),
        ]);
    }

    public function analytics(Request $request): JsonResponse
    {
        $query = Activity::with(['participants', 'organizer']);

        if ($request->filled('from')) {
            $query->whereDate('start_datetime', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $query->whereDate('start_datetime', '<=', $request->to);
        }

        $activities = $query->get();

        $byCategory = [];
        foreach (self::CATEGORIES as $cat) {
            $byCategory[$cat] = $activities->where('category', $cat)->count();
        }

        $byStatus = [];
        foreach (self::STATUSES as $status) {
            $byStatus[$status] = $activities->where('status', $status)->count();
        }

        $totalParticipants = $activities->sum(fn ($a) => $a->participants->count());
        $totalAttending = $activities->sum(fn ($a) => $a->participants->where('rsvp_status', 'Attending')->count());
        $totalPresent = $activities->sum(fn ($a) => $a->participants->where('attendance_status', 'Present')->count());

        $totalBudget = $activities->sum(fn ($a) => (float) $a->budget);
        $totalBudget2 = $activities->sum(fn ($a) => (float) ($a->budget_2 ?? 0));
        $totalActualCost = $activities->sum(fn ($a) => (float) ($a->actual_cost ?? 0));
        $totalActualCost2 = $activities->sum(fn ($a) => (float) ($a->actual_cost_2 ?? 0));

        $participationByDept = [];
        foreach ($activities as $activity) {
            foreach ($activity->participants as $p) {
                $dept = $p->user?->department?->name ?? 'Unassigned';
                if (!isset($participationByDept[$dept])) {
                    $participationByDept[$dept] = 0;
                }
                $participationByDept[$dept]++;
            }
        }

        return response()->json([
            'data' => [
                'total_activities' => $activities->count(),
                'by_category' => $byCategory,
                'by_status' => $byStatus,
                'total_participants' => $totalParticipants,
                'total_attending' => $totalAttending,
                'total_present' => $totalPresent,
                'attendance_rate' => $totalAttending > 0 ? round(($totalPresent / $totalAttending) * 100, 1) : 0,
                'total_budget' => $totalBudget,
                'total_budget_2' => $totalBudget2,
                'total_actual_cost' => $totalActualCost,
                'total_actual_cost_2' => $totalActualCost2,
                'participation_by_department' => $participationByDept,
            ],
        ]);
    }

    private function logAudit(string $action, ?Activity $activity, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $customDescription = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $activity?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'activity',
            'action' => $action,
            'subject_type' => 'Activity',
            'subject_id' => $activity?->id,
            'subject_name' => $subjectName ?? ($activity?->title ?? null),
            'description' => $customDescription ?? $this->buildDescription($action, $activity?->title ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $activityTitle): string
    {
        $name = $activityTitle ?? 'Unknown activity';

        return match ($action) {
            'created' => "Created activity \"{$name}\"",
            'updated' => "Updated activity \"{$name}\"",
            'deleted' => "Deleted activity \"{$name}\"",
            'viewed' => "Viewed activity \"{$name}\"",
            default => "{$action} activity \"{$name}\"",
        };
    }

    private function validateActivity(Request $request, ?Activity $activity = null): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'description' => ['nullable', 'string', 'max:2000'],
            'location_type' => ['nullable', Rule::in(self::LOCATION_TYPES)],
            'venue_address_or_link' => ['nullable', 'string', 'max:500'],
            'start_datetime' => ['required', 'date'],
            'end_datetime' => ['required', 'date', 'after:start_datetime'],
            'max_capacity' => ['nullable', 'integer', 'min:1'],
            'rsvp_deadline' => ['nullable', 'date'],
            'budget' => ['nullable', 'numeric', 'min:0'],
            'budget_2' => ['nullable', 'numeric', 'min:0'],
            'actual_cost' => ['nullable', 'numeric', 'min:0'],
            'actual_cost_2' => ['nullable', 'numeric', 'min:0'],
            'organizer_user_id' => ['nullable', \App\Support\TenantRule::companyUser()],
            'target_audience' => ['nullable', 'array', 'max:10'],
            'target_audience.departments' => ['nullable', 'array', 'max:200'],
            'target_audience.departments.*' => ['integer', \App\Support\TenantRule::existsForBranch('departments')],
            'target_audience.locations' => ['nullable', 'array', 'max:200'],
            'target_audience.locations.*' => ['string', 'max:255'],
        ]);
    }

    /**
     * Creates participant rows and returns them (with `user` loaded) so
     * callers can notify post-commit. Audience = members of the activity's
     * company via
     * company_user OR a branch_user row inside it — users has no company_id
     * column, so an unfiltered query would leak across tenants. Departments
     * narrow inside the company; target_audience.locations is an
     * informational free-text label list, not an entity filter.
     */
    private function createAudienceParticipants(Activity $activity): Collection
    {
        $targetAudience = $activity->target_audience ?? [];
        $departmentIds = array_filter($targetAudience['departments'] ?? []);
        $companyId = $activity->company_id;

        $existingUserIds = $activity->participants()->pluck('user_id')->all();

        $users = User::query()
            ->where(function ($q) use ($companyId) {
                $q->whereHas('companies', fn ($c) => $c->where('companies.id', $companyId))
                  ->orWhereHas('branches', fn ($b) => $b->where('branches.company_id', $companyId));
            })
            ->when(!empty($departmentIds), fn ($q) => $q->whereIn('department_id', $departmentIds))
            ->whereNotIn('id', $existingUserIds)
            ->get();

        $participants = collect();

        foreach ($users as $user) {
            $participants->push(ActivityParticipant::create([
                'activity_id' => $activity->id,
                'user_id' => $user->id,
                'company_id' => $activity->company_id,
                'branch_id' => $activity->branch_id,
                'rsvp_status' => 'Interested',
                'ticket_hash' => hash('sha256', $activity->id . $user->id . time() . Str::random(16)),
                'notified_at' => now(),
            ]));
        }

        $participants->each(fn ($p) => $p->setRelation('user', $users->firstWhere('id', $p->user_id)));

        return $participants;
    }
}
