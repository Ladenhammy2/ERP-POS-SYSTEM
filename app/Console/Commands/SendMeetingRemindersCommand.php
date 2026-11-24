<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\HRMbot\Meeting;
use App\Notifications\MeetingScheduledNotification;
use Illuminate\Console\Command;
use Carbon\Carbon;

class SendMeetingRemindersCommand extends Command
{
    protected $signature = 'meetings:send-reminders';

    protected $description = 'Send 1-hour and 30-minute reminders, started and completed notifications to attendees per company timezone';

    public function handle(): int
    {
        $companies = Company::where('is_active', true)->get();

        if ($companies->isEmpty()) {
            $this->info(__('No active companies found.'));
            return Command::SUCCESS;
        }

        $totalSent = 0;

        foreach ($companies as $company) {
            $timezone = $company->timezone ?: config('app.timezone', 'UTC');
            $now = Carbon::now($timezone);

            $this->info(__('Processing company: :p1 (timezone: :p2) — now: :p3', ['p1' => $company->name, 'p2' => $timezone, 'p3' => $now->toDateTimeString()]));

            $sent = 0;
            $sent += $this->sendRemindersForWindow($company->id, $now, 60, '1h', 'reminder_1h_sent_at');
            $sent += $this->sendRemindersForWindow($company->id, $now, 30, '30m', 'reminder_30m_sent_at');
            $sent += $this->sendCustomReminders($company->id, $now);
            $sent += $this->sendStartedNotifications($company->id, $now);
            $sent += $this->sendCompletedNotifications($company->id, $now);

            if ($sent > 0) {
                $this->info(__('  Company :p1: sent :p2 notification(s).', ['p1' => $company->name, 'p2' => $sent]));
            }

            $totalSent += $sent;
        }

        $this->info(__('Sent :p1 meeting notification(s) across all companies.', ['p1' => $totalSent]));

        return Command::SUCCESS;
    }

    private function sendRemindersForWindow(int $companyId, Carbon $now, int $minutesBefore, string $reminderType, string $pivotColumn): int
    {
        $windowEnd = $now->copy()->addMinutes($minutesBefore);

        $meetings = Meeting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', 'scheduled')
            ->whereDate('meeting_date', '>=', $now->toDateString())
            ->whereDate('meeting_date', '<=', $windowEnd->toDateString())
            ->with('attendees')
            ->get()
            ->filter(function (Meeting $meeting) use ($now, $windowEnd) {
                $dateStr = $meeting->getRawOriginal('meeting_date');
                $startDateTime = Carbon::parse("{$dateStr} {$meeting->start_time}", $now->getTimezone());
                return $startDateTime->greaterThan($now) && $startDateTime->lessThanOrEqualTo($windowEnd);
            });

        $sent = 0;

        foreach ($meetings as $meeting) {
            foreach ($meeting->attendees as $attendee) {
                if ($attendee->pivot->$pivotColumn) {
                    continue;
                }
                // Attendees who chose custom offsets are handled by
                // sendCustomReminders — the fixed sends don't apply.
                if ($attendee->pivot->custom_reminders !== null) {
                    continue;
                }

                $attendee->notify(new MeetingScheduledNotification($meeting, isReminder: true, reminderType: $reminderType));

                $meeting->attendees()->updateExistingPivot($attendee->id, [
                    $pivotColumn => now(),
                ]);

                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Per-user reminder offsets (custom_reminders on the pivot). A set
     * custom list REPLACES the fixed 60m/30m sends for that attendee —
     * including an empty list meaning "no reminders". Sends are tracked
     * in the reminders_sent JSON map {offsetMinutes: iso time}.
     */
    private function sendCustomReminders(int $companyId, Carbon $now): int
    {
        $maxOffset = 1440; // longest allowed lead
        $windowEnd = $now->copy()->addMinutes($maxOffset);

        $meetings = Meeting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', 'scheduled')
            ->whereDate('meeting_date', '>=', $now->toDateString())
            ->whereDate('meeting_date', '<=', $windowEnd->toDateString())
            ->with('attendees')
            ->get()
            ->filter(function (Meeting $meeting) use ($now, $windowEnd) {
                $dateStr = $meeting->getRawOriginal('meeting_date');
                $start = Carbon::parse("{$dateStr} {$meeting->start_time}", $now->getTimezone());
                return $start->greaterThan($now) && $start->lessThanOrEqualTo($windowEnd);
            });

        $sent = 0;
        foreach ($meetings as $meeting) {
            $dateStr = $meeting->getRawOriginal('meeting_date');
            $start = Carbon::parse("{$dateStr} {$meeting->start_time}", $now->getTimezone());
            foreach ($meeting->attendees as $attendee) {
                $custom = $attendee->pivot->custom_reminders;
                if ($custom === null) {
                    continue;
                }
                $offsets = array_filter(array_map('intval', (array) json_decode($custom, true)));
                if (empty($offsets)) {
                    continue; // opted out of all reminders
                }
                $sentMap = (array) json_decode($attendee->pivot->reminders_sent ?? 'null', true) ?: [];
                $changed = false;
                foreach ($offsets as $off) {
                    if ($off <= 0 || isset($sentMap[$off])) {
                        continue;
                    }
                    // Send once the meeting start enters this offset window.
                    if ($start->diffInMinutes($now, false) > $off) {
                        continue;
                    }
                    $attendee->notify(new MeetingScheduledNotification(
                        $meeting, isReminder: true, reminderType: $off . 'm'));
                    $sentMap[$off] = now()->toIso8601String();
                    $changed = true;
                    $sent++;
                }
                if ($changed) {
                    $meeting->attendees()->updateExistingPivot($attendee->id, [
                        'reminders_sent' => json_encode($sentMap),
                    ]);
                }
            }
        }
        return $sent;
    }

    private function sendStartedNotifications(int $companyId, Carbon $now): int
    {
        $windowStart = $now->copy()->subMinutes(5);

        $meetings = Meeting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', 'scheduled')
            ->whereDate('meeting_date', '>=', $windowStart->toDateString())
            ->whereDate('meeting_date', '<=', $now->toDateString())
            ->with(['attendees', 'organizer'])
            ->get()
            ->filter(function (Meeting $meeting) use ($now, $windowStart) {
                $dateStr = $meeting->getRawOriginal('meeting_date');
                $startDateTime = Carbon::parse("{$dateStr} {$meeting->start_time}", $now->getTimezone());
                return $startDateTime->lessThanOrEqualTo($now) && $startDateTime->greaterThanOrEqualTo($windowStart);
            });

        $sent = 0;

        foreach ($meetings as $meeting) {
            foreach ($meeting->attendees as $attendee) {
                if ($attendee->pivot->started_notification_sent_at) {
                    continue;
                }

                $attendee->notify(new MeetingScheduledNotification($meeting, isStarted: true, reminderType: 'started'));

                $meeting->attendees()->updateExistingPivot($attendee->id, [
                    'started_notification_sent_at' => now(),
                ]);

                $sent++;
            }

            if ($meeting->organizer && !$meeting->attendees->contains('id', $meeting->organizer->id)) {
                $meeting->organizer->notify(new MeetingScheduledNotification($meeting, isStarted: true, reminderType: 'started'));
                $sent++;
            }

            $meeting->update(['status' => 'started']);
        }

        return $sent;
    }

    private function sendCompletedNotifications(int $companyId, Carbon $now): int
    {
        $windowStart = $now->copy()->subMinutes(5);

        $meetings = Meeting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('status', ['scheduled', 'started'])
            ->whereDate('meeting_date', '>=', $windowStart->toDateString())
            ->whereDate('meeting_date', '<=', $now->toDateString())
            ->with(['attendees', 'organizer'])
            ->get()
            ->filter(function (Meeting $meeting) use ($now, $windowStart) {
                $dateStr = $meeting->getRawOriginal('meeting_date');
                $endDateTime = Carbon::parse("{$dateStr} {$meeting->end_time}", $now->getTimezone());
                return $endDateTime->lessThanOrEqualTo($now) && $endDateTime->greaterThanOrEqualTo($windowStart);
            });

        $sent = 0;

        foreach ($meetings as $meeting) {
            foreach ($meeting->attendees as $attendee) {
                if ($attendee->pivot->completed_notification_sent_at) {
                    continue;
                }

                $attendee->notify(new MeetingScheduledNotification($meeting, isCompleted: true, reminderType: 'completed'));

                $meeting->attendees()->updateExistingPivot($attendee->id, [
                    'completed_notification_sent_at' => now(),
                ]);

                $sent++;
            }

            if ($meeting->organizer && !$meeting->attendees->contains('id', $meeting->organizer->id)) {
                $meeting->organizer->notify(new MeetingScheduledNotification($meeting, isCompleted: true, reminderType: 'completed'));
                $sent++;
            }

            $meeting->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);
        }

        return $sent;
    }
}
