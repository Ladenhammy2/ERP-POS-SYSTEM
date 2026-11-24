<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;

use App\Models\HRMbot\Meeting;
use App\Models\HRMbot\AuditLog;
use App\Models\User;
use App\Notifications\MeetingScheduledNotification;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Carbon\Carbon;
use App\Support\TableParams;

class MeetingController extends Controller
{
    use SortsTable, ExportsTable;

    private const TYPES = ['physical', 'virtual', 'hybrid'];

    // Fields an attendee can see — a change to any of them triggers the
    // "meeting updated" notification to pre-existing attendees.
    private const ATTENDEE_VISIBLE_FIELDS = [
        'title', 'description', 'agenda', 'meeting_date', 'start_time',
        'end_time', 'type', 'location', 'meeting_link', 'organizer_user_id',
        'notes',
    ];

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);
        $query = Meeting::with(['organizer', 'creator', 'updater', 'attendees']);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($innerQuery) use ($search) {
                $innerQuery->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        if ($request->filled('organizer_user_id')) {
            $query->where('organizer_user_id', $request->organizer_user_id);
        }

        if ($request->filled('from')) {
            $query->whereDate('meeting_date', '>=', $request->from);
        }

        if ($request->filled('to')) {
            $query->whereDate('meeting_date', '<=', $request->to);
        }
        if ($request->filled('view')) {
            match ($request->view) {
                'upcoming' => $query->where('status', 'scheduled')->whereDate('meeting_date', '>=', today()),
                'completed' => $query->where('status', 'completed'),
                'cancelled' => $query->where('status', 'cancelled'),
                default => null,
            };
        }

        $this->applySort($query, $request, [
            'title' => 'title',
            'meeting_date' => 'meeting_date',
            'start_time' => 'start_time',
            'type' => 'type',
            'location' => 'location',
            'status' => 'status',
            'created_at' => 'created_at',
        ], 'meeting_date', 'desc');
        $query->orderBy('start_time');

        if ($response = $this->exportTable($request, clone $query, 'meetings', [
            ['key' => 'title', 'label' => __('Title'), 'accessor' => fn ($row) => $row->title],
            ['key' => 'meeting_date', 'label' => __('Date'), 'accessor' => fn ($row) => $row->meeting_date?->format('Y-m-d')],
            ['key' => 'time', 'label' => __('Time'), 'accessor' => fn ($row) => substr((string) $row->start_time, 0, 5).' - '.substr((string) $row->end_time, 0, 5)],
            ['key' => 'type', 'label' => __('Type'), 'accessor' => fn ($row) => $row->type],
            ['key' => 'organizer', 'label' => __('Organizer'), 'accessor' => fn ($row) => $row->organizer->name ?? ''],
            ['key' => 'location', 'label' => __('Location'), 'accessor' => fn ($row) => $row->type === 'virtual' ? $row->meeting_link : $row->location],
            ['key' => 'status', 'label' => __('Status'), 'accessor' => fn ($row) => $row->status],
        ])) {
            return $response;
        }

        // Private meetings exist only for their participants — everyone
        // else (including meetings.view staff) sees at most "Busy" via
        // availability. Applied to rows AND the count strip.
        $visibleTo = function ($q) {
            $q->where('is_private', false)
                ->orWhere('organizer_user_id', Auth::id())
                ->orWhereHas('attendees', fn ($a) => $a->where('users.id', Auth::id()));
        };
        $query->where($visibleTo);

        $meetings = $query->paginate(TableParams::perPage($request, 25));
        $countsBase = Meeting::where($visibleTo);

        return response()->json($meetings->toArray() + [
            'counts' => [
                'all' => (clone $countsBase)->count(),
                'upcoming' => (clone $countsBase)->where('status', 'scheduled')->whereDate('meeting_date', '>=', today())->count(),
                'completed' => (clone $countsBase)->where('status', 'completed')->count(),
                'cancelled' => (clone $countsBase)->where('status', 'cancelled')->count(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateMeeting($request);

        $pastError = $this->validateNotInPast($validated);
        if ($pastError) {
            return $pastError;
        }

        $companyError = $this->validateOrganizerCompany($validated['organizer_user_id']);
        if ($companyError) {
            return $companyError;
        }

        $typeError = $this->validateTypeSpecificFields($validated);
        if ($typeError) {
            return $typeError;
        }

        $attendeeIds = $this->resolveAttendees($request);

        if ($attendeeIds && ($capError = $this->invitationCapError(count($attendeeIds), count($attendeeIds)))) {
            return $capError;
        }

        // Retried save? Return the meeting the first attempt already
        // created — no second row, no second batch of invitations.
        if (!empty($validated['client_request_id'])) {
            $existing = Meeting::where('client_request_id', $validated['client_request_id'])->first();
            if ($existing) {
                return response()->json([
                    'message' => __('Meeting already created'),
                    'data' => $existing->load(['organizer', 'creator', 'updater', 'attendees']),
                    'idempotent_replay' => true,
                ]);
            }
        }

        // Shared warning surface — the page and the assistant must flag the
        // same conflicts. Warnings never block a save.
        $conflicts = app(\App\Services\HRMbot\MeetingConflictService::class)->conflictsFor(
            (int) $validated['organizer_user_id'], $attendeeIds ?? [],
            $validated['meeting_date'], $validated['start_time'], $validated['end_time'],
        );

        $meeting = DB::transaction(function () use ($validated, $attendeeIds) {
            $meeting = Meeting::create(array_merge([
                'status' => 'scheduled',
                // An explicit request value wins; otherwise the company's
                // visibility default applies (policy store, not hardcode).
                'is_private' => (bool) ($validated['is_private']
                    ?? ((\App\Services\HRMbot\CalendarPolicy::for()['default_visibility'] ?? '') === 'private')),
                'type' => $validated['type'] ?? 'physical',
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
                // Company-level row — visibility is the attendee list, not a
                // branch stamp (SCOPE-001). Explicit NULL defeats the
                // creating-hook session-branch auto-fill.
                'branch_id' => null,
            ], $validated));

            if ($attendeeIds) {
                $meeting->attendees()->sync($attendeeIds);
                // update() on the relation writes to USERS — the pivot needs
                // its own query.
                $meeting->attendees()->newPivotQuery()
                    ->where('meeting_id', $meeting->id)
                    ->whereIn('user_id', $attendeeIds)
                    ->update(['notified_at' => now()]);
            }

            $this->logAudit('created', $meeting, null, $meeting->getAttributes());

            return $meeting;
        });

        if ($attendeeIds) {
            $this->notifyAttendees($meeting, $attendeeIds);
        }

        $meeting->load(['organizer', 'creator', 'updater', 'attendees']);

        return response()->json([
            'message' => __('Meeting created successfully'),
            'data' => $meeting,
            'conflicts' => $conflicts,
        ], 201);
    }

    // A private meeting is not merely detail-hidden — it does not exist
    // for anyone outside its participant list. 404, not 403, so probing
    // for ids cannot even confirm existence.
    private function guardPrivateMeeting(Meeting $meeting): void
    {
        if (!$meeting->is_private) {
            return;
        }
        $uid = Auth::id();
        if ($meeting->organizer_user_id === $uid
            || $meeting->attendees()->where('users.id', $uid)->exists()) {
            return;
        }
        abort(404);
    }

    public function show(Meeting $meeting): JsonResponse
    {
        $this->guardPrivateMeeting($meeting);
        $meeting->load(['organizer', 'creator', 'updater', 'attendees']);

        $this->logAudit('viewed', $meeting);

        return response()->json(['data' => $meeting]);
    }

    public function update(Request $request, Meeting $meeting): JsonResponse
    {
        $this->guardPrivateMeeting($meeting);
        $validated = $this->validateMeeting($request, $meeting);

        // The future-time rule applies only when the schedule actually moves —
        // otherwise a past meeting could never be corrected (title, notes,
        // attendees) even though its time is already over.
        $scheduleChanged = $validated['meeting_date'] !== Carbon::parse($meeting->getRawOriginal('meeting_date'))->format('Y-m-d')
            || $validated['start_time'] !== Carbon::parse($meeting->getRawOriginal('start_time'))->format('H:i');

        if ($scheduleChanged) {
            $pastError = $this->validateNotInPast($validated, $meeting);
            if ($pastError) {
                return $pastError;
            }
        }

        $companyError = $this->validateOrganizerCompany($validated['organizer_user_id']);
        if ($companyError) {
            return $companyError;
        }

        $typeError = $this->validateTypeSpecificFields($validated);
        if ($typeError) {
            return $typeError;
        }

        $attendeeIds = $this->resolveAttendees($request);
        $existingIds = $meeting->attendees()->pluck('users.id')->toArray();
        $newIds = $attendeeIds !== null ? array_values(array_diff($attendeeIds, $existingIds)) : [];
        $fieldsChanged = false;

        if ($attendeeIds !== null && ($capError = $this->invitationCapError(count($attendeeIds), count($newIds)))) {
            return $capError;
        }

        $conflicts = app(\App\Services\HRMbot\MeetingConflictService::class)->conflictsFor(
            (int) $validated['organizer_user_id'], $attendeeIds ?? $existingIds,
            $validated['meeting_date'], $validated['start_time'], $validated['end_time'],
            $meeting->id,
        );

        DB::transaction(function () use ($meeting, $validated, $attendeeIds, $newIds, &$fieldsChanged) {
            $oldValues = $meeting->getAttributes();

            $meeting->update(array_merge($validated, [
                // Normalize to the stored 'H:i:s' shape so an unchanged
                // time doesn't register as dirty (form submits 'H:i').
                'start_time' => strlen($validated['start_time']) === 5 ? $validated['start_time'].':00' : $validated['start_time'],
                'end_time' => strlen($validated['end_time']) === 5 ? $validated['end_time'].':00' : $validated['end_time'],
                'type' => $validated['type'] ?? $meeting->type,
                'updated_by' => Auth::id(),
            ]));

            $fieldsChanged = $meeting->wasChanged(self::ATTENDEE_VISIBLE_FIELDS);

            if ($attendeeIds !== null) {
                $meeting->attendees()->sync($attendeeIds);
                if (!empty($newIds)) {
                    $meeting->attendees()->newPivotQuery()
                        ->where('meeting_id', $meeting->id)
                        ->whereIn('user_id', $newIds)
                        ->update(['notified_at' => now()]);
                }
            }

            $this->logAudit('updated', $meeting, $oldValues, $meeting->fresh()->getAttributes());
        });

        $meeting->load(['organizer', 'creator', 'updater', 'attendees']);

        if (!empty($newIds)) {
            $this->notifyAttendees($meeting, $newIds);
        }

        if ($fieldsChanged) {
            $returningIds = array_diff($attendeeIds ?? $existingIds, $newIds);
            $this->notifyChange($meeting, 'updated', $returningIds);
        }

        return response()->json([
            'message' => __('Meeting updated successfully'),
            'data' => $meeting->fresh(['organizer', 'creator', 'updater', 'attendees']),
            'conflicts' => $conflicts,
        ]);
    }

    public function postpone(Meeting $meeting): JsonResponse
    {
        $this->guardPrivateMeeting($meeting);
        if ($meeting->status !== 'scheduled') {
            return response()->json(['message' => __('Only a scheduled meeting can be postponed.')], 422);
        }

        DB::transaction(function () use ($meeting) {
            $oldValues = $meeting->getAttributes();
            $meeting->update(['status' => 'postponed', 'updated_by' => Auth::id()]);
            $this->logAudit('postponed', $meeting, $oldValues, $meeting->fresh()->getAttributes());
        });

        $this->notifyChange($meeting, 'postponed');

        return response()->json(['message' => __('Meeting postponed'), 'data' => $meeting->fresh(['organizer', 'creator', 'updater', 'attendees'])]);
    }

    public function resume(Meeting $meeting): JsonResponse
    {
        $this->guardPrivateMeeting($meeting);
        if ($meeting->status !== 'postponed') {
            return response()->json(['message' => __('Only a postponed meeting can be resumed.')], 422);
        }

        $startDateTime = Carbon::parse("{$meeting->getRawOriginal('meeting_date')} {$meeting->start_time}", $this->companyTz());
        if ($startDateTime->isPast()) {
            return response()->json([
                'message' => __("This meeting's scheduled time has passed. Edit the date and time to a future slot before resuming."),
            ], 422);
        }

        DB::transaction(function () use ($meeting) {
            $oldValues = $meeting->getAttributes();
            $meeting->update(['status' => 'scheduled', 'cancelled_at' => null, 'updated_by' => Auth::id()]);
            $this->logAudit('resumed', $meeting, $oldValues, $meeting->fresh()->getAttributes());
        });

        $this->notifyChange($meeting, 'resumed');

        return response()->json(['message' => __('Meeting resumed — it is scheduled again'), 'data' => $meeting->fresh(['organizer', 'creator', 'updater', 'attendees'])]);
    }

    public function cancel(Request $request, Meeting $meeting): JsonResponse
    {
        $this->guardPrivateMeeting($meeting);
        if (in_array($meeting->status, ['completed', 'cancelled'], true)) {
            return response()->json(['message' => __('A :p1 meeting cannot be cancelled.', ['p1' => $meeting->status])], 422);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($meeting, $validated) {
            $oldValues = $meeting->getAttributes();
            $meeting->update([
                'status' => 'cancelled', 'cancelled_at' => now(), 'updated_by' => Auth::id(),
                'cancellation_reason' => isset($validated['reason'])
                    ? \App\Services\HtmlSanitizer::clean($validated['reason']) : null,
            ]);
            $this->logAudit('cancelled', $meeting, $oldValues, $meeting->fresh()->getAttributes());
        });

        $this->notifyChange($meeting, 'cancelled');

        return response()->json(['message' => __('Meeting cancelled'), 'data' => $meeting->fresh(['organizer', 'creator', 'updater', 'attendees'])]);
    }

    public function complete(Meeting $meeting): JsonResponse
    {
        $this->guardPrivateMeeting($meeting);
        if (in_array($meeting->status, ['completed', 'cancelled'], true)) {
            return response()->json(['message' => __('A :p1 meeting cannot be marked completed.', ['p1' => $meeting->status])], 422);
        }

        DB::transaction(function () use ($meeting) {
            $oldValues = $meeting->getAttributes();
            $meeting->update(['status' => 'completed', 'completed_at' => now(), 'updated_by' => Auth::id()]);
            $this->logAudit('completed', $meeting, $oldValues, $meeting->fresh()->getAttributes());
        });

        $this->notifyChange($meeting, 'completed');

        return response()->json(['message' => __('Meeting marked completed'), 'data' => $meeting->fresh(['organizer', 'creator', 'updater', 'attendees'])]);
    }

    public function destroy(Meeting $meeting): JsonResponse
    {
        $this->guardPrivateMeeting($meeting);
        $oldValues = $meeting->getAttributes();
        $meetingTitle = $meeting->title;

        $meeting->delete();

        $this->logAudit('deleted', null, $oldValues, null, $meetingTitle);

        return response()->json([
            'message' => __('Meeting deleted successfully'),
        ]);
    }

    private function logAudit(string $action, ?Meeting $meeting, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $meeting?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'meeting',
            'action' => $action,
            'subject_type' => 'Meeting',
            'subject_id' => $meeting?->id,
            'subject_name' => $subjectName ?? ($meeting?->title ?? null),
            'description' => $this->buildDescription($action, $meeting?->title ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $meetingTitle): string
    {
        $name = $meetingTitle ?? 'Unknown meeting';

        return match ($action) {
            'created' => "Created meeting \"{$name}\"",
            'updated' => "Updated meeting \"{$name}\"",
            'deleted' => "Deleted meeting \"{$name}\"",
            'viewed' => "Viewed meeting \"{$name}\"",
            default => "{$action} meeting \"{$name}\"",
        };
    }

    /** Validation rules for event create/update — the assistant form
     *  schema reads these so tool output and the page always agree. */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'agenda' => ['nullable', 'string', 'max:2000'],
            'meeting_date' => ['required', 'date'],
            'start_time' => ['required_unless:is_all_day,1,true', 'nullable', 'date_format:H:i'],
            'end_time' => ['required_unless:is_all_day,1,true', 'nullable', 'date_format:H:i', 'after:start_time'],
            'type' => ['nullable', Rule::in(self::TYPES)],
            'location' => ['nullable', 'string', 'max:255'],
            'meeting_link' => ['nullable', 'url', 'max:1000'],
            'organizer_user_id' => ['required', \App\Support\TenantRule::companyUser()],
            'notes' => ['nullable', 'string', 'max:2000'],
            'attendee_ids' => ['nullable', 'array', 'max:500'],
            'attendee_ids.*' => ['integer', \App\Support\TenantRule::companyUser()],
            // Private = organiser + attendees ONLY; invisible to everyone
            // else (staff, admins) — enforced here, not by prompts.
            'is_private' => ['nullable', 'boolean'],
            // All-day = day-scoped event; times default to the full day.
            'is_all_day' => ['nullable', 'boolean'],
            // Idempotency key — a retried save replays the same row instead
            // of creating a second meeting with duplicated invitations.
            'client_request_id' => ['nullable', 'string', 'max:64'],
        ];
    }

    private function validateMeeting(Request $request, ?Meeting $meeting = null): array
    {
        $validated = $request->validate($this->rules());
        if (! empty($validated['is_all_day'])) {
            $validated['start_time'] = $validated['start_time'] ?? '00:00';
            $validated['end_time'] = $validated['end_time'] ?? '23:59';
        }
        return $validated;
    }

    // Invitation abuse caps — one event can't mail-bomb the company and the
    // AI path can't trickle unlimited invitations through repeated calls.
    private const MAX_ATTENDEES_PER_EVENT = 20;
    private const MAX_INVITATIONS_PER_DAY = 60;

    private function invitationCapError(int $eventAttendees, int $newInvites): ?JsonResponse
    {
        // Caps live in the company's policy row; constants are only the
        // fallback for an unset row.
        $policy = \App\Services\HRMbot\CalendarPolicy::for();
        $maxEvent = (int) ($policy['max_attendees_per_event'] ?? self::MAX_ATTENDEES_PER_EVENT);
        $maxDay = (int) ($policy['max_invitations_per_day'] ?? self::MAX_INVITATIONS_PER_DAY);
        if ($eventAttendees > $maxEvent) {
            return response()->json([
                'message' => __('A meeting can have at most :p1 attendees.', ['p1' => $maxEvent]),
                'errors' => ['attendee_ids' => ['Too many attendees.']],
            ], 422);
        }
        $sentToday = DB::table('meeting_user')
            ->join('meetings', 'meetings.id', '=', 'meeting_user.meeting_id')
            ->where('meetings.organizer_user_id', Auth::id())
            ->whereDate('meeting_user.created_at', now($this->companyTz())->toDateString())
            ->count();
        if ($sentToday + $newInvites > $maxDay) {
            return response()->json([
                'message' => __('Daily invitation limit reached (:p1). Try again tomorrow.', ['p1' => $maxDay]),
            ], 422);
        }
        return null;
    }

    private function companyTz(): string
    {
        $companyId = Session::get('current_company_id');
        return $companyId
            ? (\App\Models\Company::withoutGlobalScopes()->find($companyId)?->timezone ?? config('app.timezone', 'UTC'))
            : config('app.timezone', 'UTC');
    }

    private function validateNotInPast(array $validated, ?Meeting $meeting = null): ?JsonResponse
    {
        $dateStr = $validated['meeting_date'] ?? null;
        $startTime = $validated['start_time'] ?? null;

        if (!$dateStr || !$startTime) {
            return null;
        }

        // Meeting times are company-local — "past" is judged on the
        // company's clock, not the server's app timezone.
        $startDateTime = Carbon::parse("{$dateStr} {$startTime}", $this->companyTz());

        if ($startDateTime->isPast()) {
            return response()->json([
                'message' => __('The meeting date and time cannot be in the past. Please select a future date and time.'),
                'errors' => [
                    'meeting_date' => ['The meeting date and time must be in the future.'],
                    'start_time' => ['The start time must be in the future.'],
                ],
            ], 422);
        }

        return null;
    }

    private function validateOrganizerCompany(int $organizerUserId): ?JsonResponse
    {
        $companyId = Session::get('current_company_id');

        if (!$companyId) {
            return null;
        }

        $belongsToCompany = User::whereKey($organizerUserId)
            ->whereHas('companies', function ($query) use ($companyId) {
                $query->where('companies.id', $companyId);
            })
            ->exists();

        if ($belongsToCompany) {
            return null;
        }

        return response()->json([
            'message' => __('The selected organizer is not assigned to the current company.'),
        ], 422);
    }

    private function validateTypeSpecificFields(array $validated): ?JsonResponse
    {
        $type = $validated['type'] ?? 'physical';

        if ($type === 'virtual' && empty($validated['meeting_link'])) {
            return response()->json([
                'message' => __('A meeting link is required for virtual meetings.'),
            ], 422);
        }

        if ($type === 'physical' && empty($validated['location'])) {
            return response()->json([
                'message' => __('A location is required for physical meetings.'),
            ], 422);
        }

        return null;
    }

    // Validation (attendee_ids.* → TenantRule::companyUser) is the tenant gate —
    // it rejects cross-company ids with a visible 422. Re-filtering here would
    // silently drop legitimate branch-only users (companyUser accepts
    // branch_user membership, User::companies() does not).
    private function resolveAttendees(Request $request): ?array
    {
        if (!$request->has('attendee_ids')) {
            return null;
        }

        return array_values(array_filter(array_map('intval', (array) $request->input('attendee_ids', []))));
    }

    // Invite notification — the pivot `notified_at` stamp happens inside the
    // caller's transaction; the send itself is a post-commit side effect.
    private function notifyAttendees(Meeting $meeting, array $attendeeIds): void
    {
        foreach (User::whereKey($attendeeIds)->get() as $attendee) {
            $attendee->notify(new MeetingScheduledNotification($meeting));
        }
    }

    // "Changed" notification — attendees (optionally a subset) plus the
    // organizer, matching the scheduler's started/completed fan-out.
    private function notifyChange(Meeting $meeting, string $changeType, ?array $attendeeIds = null): void
    {
        $meeting->loadMissing(['attendees', 'organizer']);

        $targets = $attendeeIds === null
            ? $meeting->attendees
            : $meeting->attendees->whereIn('id', $attendeeIds);

        foreach ($targets as $attendee) {
            $attendee->notify(new MeetingScheduledNotification($meeting, changeType: $changeType));
        }

        if ($meeting->organizer && !$targets->contains('id', $meeting->organizer->id)) {
            $meeting->organizer->notify(new MeetingScheduledNotification($meeting, changeType: $changeType));
        }
    }
}
