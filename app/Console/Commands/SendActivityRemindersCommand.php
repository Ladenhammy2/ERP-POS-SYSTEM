<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityParticipant;
use App\Notifications\ActivityPublishedNotification;
use Illuminate\Console\Command;
use Carbon\Carbon;

class SendActivityRemindersCommand extends Command
{
    protected $signature = 'activities:send-reminders';

    protected $description = 'Send 24h and 1h reminders to participants and auto-start/auto-complete activities per company timezone';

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
            $sent += $this->sendRemindersForWindow($company->id, $now, 1440, '24h');
            $sent += $this->sendRemindersForWindow($company->id, $now, 60, '1h');
            $sent += $this->autoStartActivities($company->id, $now);
            $sent += $this->autoCompleteActivities($company->id, $now);

            if ($sent > 0) {
                $this->info(__('  Company :p1: sent :p2 notification(s).', ['p1' => $company->name, 'p2' => $sent]));
            }

            $totalSent += $sent;
        }

        $this->info(__('Sent :p1 activity notification(s) across all companies.', ['p1' => $totalSent]));

        return Command::SUCCESS;
    }

    private function sendRemindersForWindow(int $companyId, Carbon $now, int $minutesBefore, string $reminderType): int
    {
        $windowEnd = $now->copy()->addMinutes($minutesBefore);

        $activities = Activity::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('status', ['Published', 'Ongoing'])
            ->where('start_datetime', '>', $now->toDateTimeString())
            ->where('start_datetime', '<=', $windowEnd->toDateTimeString())
            ->with('participants.user')
            ->get();

        $sent = 0;

        // Each window has its own sent-marker so a participant gets exactly
        // one 24h and one 1h reminder — without the guard the 1h mail fired
        // on every 5-minute run through the whole window.
        $reminderColumn = $reminderType === '24h' ? 'reminder_sent_at' : 'reminder_1h_sent_at';

        foreach ($activities as $activity) {
            foreach ($activity->participants as $participant) {
                if ($participant->rsvp_status !== 'Attending' || $participant->{$reminderColumn}) {
                    continue;
                }

                $participant->user->notify(new ActivityPublishedNotification(
                    $activity,
                    isReminder: true,
                    reminderType: $reminderType,
                    ticketHash: $participant->ticket_hash,
                ));

                $participant->update([$reminderColumn => now()]);

                $sent++;
            }
        }

        return $sent;
    }

    private function autoStartActivities(int $companyId, Carbon $now): int
    {
        // Published → Ongoing once the start time arrives. Activities whose
        // end has already passed go straight to Completed via autoComplete
        // below instead of flashing Ongoing for one scheduler tick.
        $activities = Activity::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', 'Published')
            ->where('start_datetime', '<=', $now->toDateTimeString())
            ->where('end_datetime', '>', $now->toDateTimeString())
            ->get();

        $count = 0;

        foreach ($activities as $activity) {
            $activity->update(['status' => 'Ongoing']);
            $count++;
        }

        return $count;
    }

    private function autoCompleteActivities(int $companyId, Carbon $now): int
    {
        $activities = Activity::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('status', ['Published', 'Ongoing'])
            ->where('end_datetime', '<', $now->toDateTimeString())
            ->get();

        $count = 0;

        foreach ($activities as $activity) {
            $activity->update(['status' => 'Completed']);
            $count++;
        }

        return $count;
    }
}
