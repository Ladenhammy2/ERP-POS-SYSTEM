<?php

namespace Modules\Accounting\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Accounting\Models\PostingFailure;

/**
 * Alert on a durable journal-posting failure — the source record committed
 * but its journal did not. Sent to company users who can fix it
 * (accounting.manage holders and admins), throttled by
 * acc_posting_failures.notified_at.
 */
class AccountingPostingFailedNotification extends Notification
{
    use Queueable;

    public function __construct(public PostingFailure $failure)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject("Accounting posting failed: {$this->failure->source_type} #{$this->failure->source_id}")
            ->greeting("Hello {$notifiable->name},")
            ->line("A journal could not be posted for **{$this->failure->source_type} #{$this->failure->source_id}** "
                . "(company {$this->failure->company_id}). The source record was saved, but the ledger "
                . "is now missing its journal entry.")
            ->line("**Error:** {$this->failure->error}")
            ->line('Open Accounting → Integrity to review the failure and repost it once the cause is fixed.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'accounting_posting_failed',
            'company_id' => $this->failure->company_id,
            'source_type' => $this->failure->source_type,
            'source_id' => $this->failure->source_id,
            'error' => $this->failure->error,
        ];
    }
}
