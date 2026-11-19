<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Delivery lifecycle notifications — the requesting employee is told on
 * every decision and status change; approvers are told when a request
 * arrives. Messages come from these templates only — never model text.
 */
class DeliveryStatusNotification extends Notification
{
    use Queueable;

    public const KINDS = [
        'submitted', 'approved', 'rejected',
        'dispatched', 'delivered', 'completed', 'cancelled',
    ];

    public function __construct(
        public int $deliveryId,
        public string $deliveryNumber,
        public string $employeeName,
        public string $kind,
        public ?string $detail = null,
        public ?int $companyId = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject("Delivery {$this->kindLabel()}: {$this->deliveryNumber}")
            ->greeting("Hello {$notifiable->name},")
            ->line($this->line())
            ->when($this->detail, fn ($m) => $m->line($this->detail));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'delivery_id' => $this->deliveryId,
            'delivery_number' => $this->deliveryNumber,
            'employee' => $this->employeeName,
            'kind' => $this->kind,
            'detail' => $this->detail,
            'company_id' => $this->companyId,
        ];
    }

    private function kindLabel(): string
    {
        return match ($this->kind) {
            'submitted' => 'awaiting approval',
            'approved' => 'approved',
            'rejected' => 'returned for changes',
            'dispatched' => 'out for delivery',
            'delivered' => 'delivered',
            'completed' => 'completed',
            'cancelled' => 'cancelled',
            default => $this->kind,
        };
    }

    private function line(): string
    {
        return match ($this->kind) {
            'submitted' => "{$this->employeeName} submitted delivery {$this->deliveryNumber} for approval.",
            'approved' => "Your delivery {$this->deliveryNumber} was approved.",
            'rejected' => "Your delivery {$this->deliveryNumber} was returned for changes.",
            'dispatched' => "Your delivery {$this->deliveryNumber} is out for delivery.",
            'delivered' => "Your delivery {$this->deliveryNumber} was marked delivered.",
            'completed' => "Your delivery {$this->deliveryNumber} is complete.",
            'cancelled' => "Your delivery {$this->deliveryNumber} was cancelled.",
            default => "Delivery {$this->deliveryNumber}: {$this->kind}.",
        };
    }
}
