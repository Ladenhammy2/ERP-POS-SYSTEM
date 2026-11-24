<?php

namespace App\Notifications;

use App\Models\HRMbot\Meeting;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MeetingScheduledNotification extends Notification
{
    use Queueable;

    public function __construct(
        public Meeting $meeting,
        public bool $isReminder = false,
        public ?string $reminderType = null, // '1h', '30m', 'started', or 'completed'
        public bool $isStarted = false,
        public bool $isCompleted = false,
        // 'updated', 'postponed', 'resumed', 'cancelled', 'completed' — manual
        // edits / lifecycle actions (the scheduler uses the flags above).
        public ?string $changeType = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $subject = $this->changeSubject();

        $mail = (new MailMessage())
            ->subject($subject)
            ->greeting("Hello {$notifiable->name},");

        if ($this->isCompleted || $this->changeType === 'completed') {
            $mail->line(__('The meeting **:p1** has ended.', ['p1' => $this->meeting->title]));
        } elseif ($this->changeType === 'cancelled') {
            $mail->line(__('The meeting **:p1** has been **cancelled**.', ['p1' => $this->meeting->title]));
        } elseif ($this->changeType === 'postponed') {
            $mail->line(__('The meeting **:p1** has been **postponed** — a new time will be announced.', ['p1' => $this->meeting->title]));
        } elseif ($this->changeType === 'resumed') {
            $mail->line(__('The meeting **:p1** is **back on** and remains scheduled.', ['p1' => $this->meeting->title]));
        } elseif ($this->changeType === 'updated') {
            $mail->line(__('The meeting **:p1** has been **updated** — please review the details below.', ['p1' => $this->meeting->title]));
        } elseif ($this->isStarted) {
            $mail->line(__('Your meeting **:p1** has started now.', ['p1' => $this->meeting->title]));
        } elseif ($this->isReminder) {
            $when = $this->reminderType === '30m' ? 'in 30 minutes' : 'in 1 hour';
            $mail->line(__('This is a reminder that your meeting **:p1** starts :p2.', ['p1' => $this->meeting->title, 'p2' => $when]));
        } else {
            $mail->line(__('You have been invited to a meeting: **:p1**.', ['p1' => $this->meeting->title]));
        }

        $mail->line(__('**Date:** :p1', ['p1' => $this->meeting->meeting_date->format('l, F j, Y')]))
            ->line(__('**Time:** ').substr((string) $this->meeting->start_time, 0, 5)." – ".substr((string) $this->meeting->end_time, 0, 5))
            ->line(__('**Type:** ') . ucfirst($this->meeting->type))
            ->line(__('**Organizer:** :p1', ['p1' => $this->meeting->organizer?->name]));

        if ($this->meeting->location) {
            $mail->line(__('**Location:** :p1', ['p1' => $this->meeting->location]));
        }

        if ($this->meeting->meeting_link) {
            $mail->action('Join Meeting', $this->meeting->meeting_link);
        }

        if ($this->meeting->description) {
            $mail->line(__('**Description:**'))
                ->line($this->meeting->description);
        }

        return $mail->line(__('Thank you for using our system!'));
    }

    private function changeSubject(): string
    {
        return match ($this->changeType) {
            'cancelled' => "Meeting Cancelled: {$this->meeting->title}",
            'postponed' => "Meeting Postponed: {$this->meeting->title}",
            'resumed' => "Meeting Rescheduled: {$this->meeting->title}",
            'updated' => "Meeting Updated: {$this->meeting->title}",
            'completed' => "Meeting Completed: {$this->meeting->title}",
            default => $this->isCompleted
                ? "Meeting Completed: {$this->meeting->title}"
                : ($this->isStarted
                    ? "Meeting Started: {$this->meeting->title}"
                    : ($this->isReminder
                        ? ($this->reminderType === '30m'
                            ? "Starting in 30 minutes: {$this->meeting->title}"
                            : "Starting in 1 hour: {$this->meeting->title}")
                        : "New Meeting Scheduled: {$this->meeting->title}")),
        };
    }

    public function toArray(object $notifiable): array
    {
        return [
            'meeting_id' => $this->meeting->id,
            'company_id' => $this->meeting->company_id,
            'branch_id' => $this->meeting->branch_id,
            'title' => $this->meeting->title,
            'meeting_date' => $this->meeting->meeting_date->format('Y-m-d'),
            'start_time' => $this->meeting->start_time,
            'end_time' => $this->meeting->end_time,
            'type' => $this->meeting->type,
            'location' => $this->meeting->location,
            'meeting_link' => $this->meeting->meeting_link,
            'organizer' => $this->meeting->organizer?->name,
            'is_reminder' => $this->isReminder,
            'reminder_type' => $this->reminderType,
            'is_started' => $this->isStarted,
            'is_completed' => $this->isCompleted || $this->changeType === 'completed',
            'change_type' => $this->changeType,
        ];
    }
}
