<?php

namespace App\Notifications;

use App\Models\HRMbot\Activity;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ActivityPublishedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public Activity $activity,
        public bool $isReminder = false,
        public ?string $reminderType = null,
        public ?string $ticketHash = null,
        public bool $promoted = false,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $subject = $this->promoted
            ? "You're off the waitlist: {$this->activity->title}"
            : ($this->isReminder
                ? ($this->reminderType === '1h'
                    ? "Starting in 1 hour: {$this->activity->title}"
                    : "Starting in 24 hours: {$this->activity->title}")
                : "New Activity Published: {$this->activity->title}");

        $mail = (new MailMessage())
            ->subject($subject)
            ->greeting("Hello {$notifiable->name},");

        if ($this->promoted) {
            $mail->line(__('A spot opened up — you\'ve been moved from the waitlist to **Attending** for **:p1**.', ['p1' => $this->activity->title]));
        } elseif ($this->isReminder) {
            $when = $this->reminderType === '1h' ? 'in 1 hour' : 'in 24 hours';
            $mail->line(__('This is a reminder that the activity **:p1** starts :p2.', ['p1' => $this->activity->title, 'p2' => $when]));
        } else {
            $mail->line(__('A new activity has been published: **:p1**.', ['p1' => $this->activity->title]));
        }

        $mail->line(__('**Category:** :p1', ['p1' => $this->activity->category]))
            ->line(__('**Start:** :p1', ['p1' => $this->activity->start_datetime->format('l, F j, Y g:i A')]))
            ->line(__('**End:** :p1', ['p1' => $this->activity->end_datetime->format('l, F j, Y g:i A')]))
            ->line(__('**Location Type:** :p1', ['p1' => $this->activity->location_type]));

        if ($this->activity->venue_address_or_link) {
            $mail->line(__('**Venue/Link:** :p1', ['p1' => $this->activity->venue_address_or_link]));
        }

        if ($this->activity->description) {
            $mail->line(__('**Description:**'))
                ->line($this->activity->description);
        }

        if ($this->ticketHash) {
            $mail->line(__('**Your Ticket Code:** `:p1`', ['p1' => $this->ticketHash]))
                ->line(__('Present the QR ticket from your employee portal at the check-in desk.'));
        }

        return $mail->line(__('Please RSVP from your employee portal.'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'activity_id' => $this->activity->id,
            'company_id' => $this->activity->company_id,
            'branch_id' => $this->activity->branch_id,
            'title' => $this->activity->title,
            'category' => $this->activity->category,
            'start_datetime' => $this->activity->start_datetime->format('Y-m-d H:i'),
            'end_datetime' => $this->activity->end_datetime->format('Y-m-d H:i'),
            'location_type' => $this->activity->location_type,
            'venue_address_or_link' => $this->activity->venue_address_or_link,
            'is_reminder' => $this->isReminder,
            'reminder_type' => $this->reminderType,
            'ticket_hash' => $this->ticketHash,
            'promoted' => $this->promoted,
        ];
    }
}
