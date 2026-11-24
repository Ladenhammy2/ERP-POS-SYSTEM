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
            'approved' => $mail->line(__('Your **:p1** document has been reviewed and approved.', ['p1' => $type])),
            'rejected' => $mail->line(__('Your **:p1** document was rejected.', ['p1' => $type]))
                ->line(__('**Reason:** :p1', ['p1' => $this->reason]))
                ->line(__('Please upload a corrected version from your documents page.')),
            'expired' => $mail->line(__('Your **:p1** document has passed its expiry date.', ['p1' => $type]))
                ->line(__('Please upload a renewed version from your documents page.')),
            'expiring' => $mail->line(__('Your **:p1** document is approaching its expiry date (:p2).', ['p1' => $type, 'p2' => $this->reason]))
                ->line(__('Please upload a renewed version from your documents page.')),
            default => $mail->line(__('Changes were requested on your **:p1** document.', ['p1' => $type]))
                ->line(__('**Details:** :p1', ['p1' => $this->reason]))
                ->line(__('Please upload a corrected version from your documents page.')),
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
