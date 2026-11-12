<?php

namespace Modules\Assets\Notifications;

use App\Models\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Assets\Models\AssetMaintenance;

class AssetSentForMaintenanceNotification extends Notification
{
    use Queueable;

    public function __construct(public AssetMaintenance $maintenance) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $asset = $this->maintenance->asset;
        $gateway = Company::withoutGlobalScopes()->find($this->maintenance->company_id)?->email_gateway_config ?? [];

        $mail = (new MailMessage())
            ->subject("Asset Sent for Maintenance: {$this->maintenance->maintenance_code}")
            ->greeting("Hello {$notifiable->name},")
            ->line("Asset **{$asset?->name}** ({$asset?->asset_code}) has been sent for maintenance.")
            ->line("**Maintenance Code:** {$this->maintenance->maintenance_code}")
            ->line("**Status:** " . ucfirst(str_replace('_', ' ', $this->maintenance->status)));

        if ($this->maintenance->details) {
            $mail->line("**Details:** {$this->maintenance->details}");
        }
        if ($this->maintenance->assignee) {
            $mail->line("**Assigned To:** {$this->maintenance->assignee->name}");
        }

        if (! empty($gateway['from_address'])) {
            $mail->from($gateway['from_address'], $gateway['from_name'] ?? null);
        }
        if (! empty($gateway['reply_to'])) {
            $mail->replyTo($gateway['reply_to']);
        }

        return $mail;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'asset.maintenance.sent',
            'company_id' => $this->maintenance->company_id,
            'maintenance_id' => $this->maintenance->id,
            'maintenance_code' => $this->maintenance->maintenance_code,
            'asset_id' => $this->maintenance->asset_id,
            'asset_name' => $this->maintenance->asset?->name,
            'asset_code' => $this->maintenance->asset?->asset_code,
            'title' => "Asset sent for maintenance: {$this->maintenance->asset?->name}",
        ];
    }
}
