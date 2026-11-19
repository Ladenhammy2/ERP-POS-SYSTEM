<?php

namespace App\Notifications;

use App\Models\HRMbot\EmployeeDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DocumentReviewedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public EmployeeDocument $document,
        public string $outcome,          // approved | rejected | changes_requested
        public ?string $reason = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $type = $this->document->documentType?->name ?? 'document';
        $mail = (new MailMessage())
            ->subject("Your {$type} was {$this->outcomeLabel()}")
            ->greeting("Hello {$notifiable->name},");

        return match ($this->outcome) {
            'approved' => $mail->line("Your **{$type}** document has been reviewed and approved."),
            'rejected' => $mail->line("Your **{$type}** document was rejected.")
                ->line("**Reason:** {$this->reason}")
                ->line('Please upload a corrected version from your documents page.'),
            'expired' => $mail->line("Your **{$type}** document has passed its expiry date.")
                ->line('Please upload a renewed version from your documents page.'),
            'expiring' => $mail->line("Your **{$type}** document is approaching its expiry date ({$this->reason}).")
                ->line('Please upload a renewed version from your documents page.'),
            default => $mail->line("Changes were requested on your **{$type}** document.")
                ->line("**Details:** {$this->reason}")
                ->line('Please upload a corrected version from your documents page.'),
        };
    }

    public function toArray(object $notifiable): array
    {
        return [
            'employee_document_id' => $this->document->id,
            'company_id' => $this->document->company_id,
            'branch_id' => $this->document->branch_id,
            'document_type' => $this->document->documentType?->name,
            'outcome' => $this->outcome,
            'reason' => $this->reason,
        ];
    }

    private function outcomeLabel(): string
    {
        return $this->outcome === 'changes_requested' ? 'updated' : $this->outcome;
    }
}
