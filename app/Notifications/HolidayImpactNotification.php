<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class HolidayImpactNotification extends Notification
{
    use Queueable;

    public function __construct(
        public string $holidayName,
        public string $holidayDate,      // Y-m-d
        public string $change,           // declared | moved | withdrawn
        public string $subjectLabel,     // meeting title or leave description
        public int $subjectId,
        public int $companyId,
        public string $subjectKind = 'meeting',   // meeting | leave
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject("Holiday {$this->change}: {$this->holidayName} affects your {$this->subjectKind}")
            ->greeting("Hello {$notifiable->name},")
            ->line($this->line());
    }

    public function toArray(object $notifiable): array
    {
        return [
            'holiday' => $this->holidayName,
            'holiday_date' => $this->holidayDate,
            'change' => $this->change,
            'subject_kind' => $this->subjectKind,
            'subject_id' => $this->subjectId,
            'subject_label' => $this->subjectLabel,
            'company_id' => $this->companyId,
        ];
    }

    private function line(): string
    {
        if ($this->subjectKind === 'leave') {
            return match ($this->change) {
                'withdrawn' => "The holiday **{$this->holidayName}** ({$this->holidayDate}) was withdrawn. Your approved leave **{$this->subjectLabel}** now falls on a working day — contact HR if it should be changed.",
                'moved' => "The holiday **{$this->holidayName}** moved to {$this->holidayDate}. Your approved leave **{$this->subjectLabel}** covers that day — days are not refunded automatically; contact HR if a day should be restored.",
                default => "**{$this->holidayName}** was declared a holiday on {$this->holidayDate}. Your approved leave **{$this->subjectLabel}** covers that day — days are not refunded automatically; contact HR if a day should be restored.",
            };
        }

        return match ($this->change) {
            'withdrawn' => "The holiday **{$this->holidayName}** ({$this->holidayDate}) was withdrawn. Your meeting **{$this->subjectLabel}** on that day is unaffected — it stays scheduled.",
            'moved' => "The holiday **{$this->holidayName}** moved to {$this->holidayDate}. Your meeting **{$this->subjectLabel}** now falls on a holiday — please reschedule or confirm it intentionally.",
            default => "**{$this->holidayName}** was declared a holiday on {$this->holidayDate}. Your meeting **{$this->subjectLabel}** falls on that day — please reschedule or confirm it intentionally.",
        };
    }
}
