<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Weekly-plan lifecycle notifications — the employee is told on every
 * decision, reviewers are told when a plan arrives or sits too long, and
 * the sweep uses the reminder kinds for missing/stale plans.
 */
class WeeklyPlanStatusNotification extends Notification
{
    use Queueable;

    public const KINDS = [
        'submitted', 'approved', 'rejected',
        'execution_submitted', 'execution_approved', 'execution_rejected',
        'assigned', 'reminder', 'stale', 'handover',
    ];

    public function __construct(
        public int $planId,
        public string $weekLabel,        // e.g. "23 Nov → 29 Nov 2026"
        public string $employeeName,
        public string $kind,
        public ?string $detail = null,   // rejection reason / extra line
        public ?int $companyId = null,
        public ?string $dedupeKey = null, // sweep idempotency marker
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject("Weekly plan {$this->kindLabel()}: {$this->weekLabel}")
            ->greeting("Hello {$notifiable->name},")
            ->line($this->line())
            ->when($this->detail, fn ($m) => $m->line($this->detail));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'weekly_plan_id' => $this->planId,
            'week' => $this->weekLabel,
            'employee' => $this->employeeName,
            'kind' => $this->kind,
            'detail' => $this->detail,
            'company_id' => $this->companyId,
            'dedupe_key' => $this->dedupeKey,
        ];
    }

    private function kindLabel(): string
    {
        return match ($this->kind) {
            'submitted' => 'submitted for review',
            'approved' => 'approved',
            'rejected' => 'returned for changes',
            'execution_submitted' => 'execution submitted',
            'execution_approved' => 'completed',
            'execution_rejected' => 'execution returned',
            'assigned' => 'assigned to you',
            'reminder' => 'reminder',
            'stale' => 'awaiting review',
            'handover' => 'needs handover',
            default => $this->kind,
        };
    }

    private function line(): string
    {
        return match ($this->kind) {
            'submitted' => "{$this->employeeName} submitted a weekly plan ({$this->weekLabel}) for review.",
            'approved' => "Your weekly plan ({$this->weekLabel}) was approved.",
            'rejected' => "Your weekly plan ({$this->weekLabel}) was returned for changes.",
            'execution_submitted' => "{$this->employeeName} submitted their weekly execution ({$this->weekLabel}) for final review.",
            'execution_approved' => "Your weekly execution ({$this->weekLabel}) was approved — the plan is complete.",
            'execution_rejected' => "Your weekly execution ({$this->weekLabel}) was returned — you may re-edit and resubmit.",
            'assigned' => "A weekly plan ({$this->weekLabel}) was assigned to you.",
            'reminder' => "You have no weekly plan for {$this->weekLabel} yet — create one on the Weekly Plans page.",
            'stale' => "A weekly plan from {$this->employeeName} ({$this->weekLabel}) has been waiting for review for over 3 days.",
            'handover' => "{$this->employeeName}'s weekly plan ({$this->weekLabel}) is still open but they are no longer active — review or hand it over.",
            default => "Weekly plan {$this->weekLabel}: {$this->kind}.",
        };
    }
}
