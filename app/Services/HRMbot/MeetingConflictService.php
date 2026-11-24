<?php

namespace App\Services\HRMbot;

use App\Models\HRMbot\Employee;
use App\Models\HRMbot\Holiday;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\Meeting;
use App\Models\User;
use Carbon\Carbon;

/**
 * Single source of meeting-conflict truth — the Meetings page, the
 * assistant preview and any future invitation flow all call this, so a
 * warning can never differ between surfaces. Conflicts are WARNINGS,
 * never blocks: organizers may legitimately book on a rest day.
 */
class MeetingConflictService
{
    public function __construct(private WorkingDayService $workingDays) {}

    /**
     * @return array<int, array{kind:string, message:string}>
     */
    public function conflictsFor(
        int $organizerUserId,
        array $attendeeIds,
        string $date,
        string $start,
        string $end,
        ?int $excludeMeetingId = null,
    ): array {
        $conflicts = [];
        $day = Carbon::parse($date);

        $holiday = Holiday::where('holiday_date', $date)->active()->first()
            ?? Holiday::where('is_recurring', true)->active()
                ->whereMonth('holiday_date', $day->month)
                ->whereDay('holiday_date', $day->day)
                ->first();
        if ($holiday) {
            $conflicts[] = ['kind' => 'holiday', 'message' => __(':p1 is a holiday: :p2', ['p1' => $date, 'p2' => $holiday->name])];
        }

        // Culture limits from the policy store — warnings, never blocks.
        $policy = CalendarPolicy::for();
        if (in_array($day->dayOfWeekIso, $policy['no_meeting_weekdays'] ?? [], true)) {
            $conflicts[] = ['kind' => 'no_meeting_day', 'message' => __(':p1 is a company no-meeting day', ['p1' => $day->format('l')])];
        }
        if ($start < $policy['work_start'] || $end > $policy['work_end']) {
            $conflicts[] = ['kind' => 'outside_hours', 'message' => __('Outside working hours (:p1–:p2)', ['p1' => $policy['work_start'], 'p2' => $policy['work_end']])];
        }

        $userIds = array_values(array_unique(array_merge([$organizerUserId], $attendeeIds)));
        $users = User::whereIn('id', $userIds)->get(['id', 'name']);
        $empByUser = Employee::withoutGlobalScope('branch')->whereIn('user_id', $userIds)
            ->get(['id', 'user_id', 'first_name', 'last_name'])->keyBy('user_id');

        foreach ($userIds as $uid) {
            $name = $users->firstWhere('id', $uid)?->name ?? "user {$uid}";

            $overlaps = Meeting::where('meeting_date', $date)
                ->whereNotIn('status', ['cancelled'])
                ->when($excludeMeetingId, fn ($q) => $q->where('id', '!=', $excludeMeetingId))
                ->where(fn ($q) => $q->where('organizer_user_id', $uid)
                    ->orWhereHas('attendees', fn ($q2) => $q2->where('users.id', $uid)))
                ->where('start_time', '<', $end)->where('end_time', '>', $start)
                ->count();
            if ($overlaps) {
                $conflicts[] = ['kind' => 'overlap', 'message' => __(':p1 has :p2 overlapping meeting(s)', ['p1' => $name, 'p2' => $overlaps])];
            }

            $emp = $empByUser->get($uid);
            if ($emp) {
                if (! $holiday && ! $this->workingDays->isWorkingDay($emp, $day)) {
                    $conflicts[] = ['kind' => 'rest_day', 'message' => __(':p1 is not scheduled to work that day', ['p1' => $name])];
                }
                $onLeave = LeaveRequest::withoutGlobalScope('branch')
                    ->where('employee_id', $emp->id)->where('status', 'approved')
                    ->where('start_date', '<=', $date)->where('end_date', '>=', $date)
                    ->exists();
                if ($onLeave) {
                    $conflicts[] = ['kind' => 'leave', 'message' => __(':p1 is on approved leave that day', ['p1' => $name])];
                }
            }
        }

        return $conflicts;
    }
}
