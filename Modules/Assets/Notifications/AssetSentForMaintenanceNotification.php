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
            ->subject(__('Asset Sent for Maintenance: :code', ['code' => $this->maintenance->maintenance_code]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('Asset **:name** (:code) has been sent for maintenance.', ['name' => $asset?->name, 'code' => $asset?->asset_code]))
            ->line(__('**Maintenance Code:** :code', ['code' => $this->maintenance->maintenance_code]))
            ->line(__('**Status:** :status', ['status' => ucfirst(str_replace('_', ' ', $this->maintenance->status))]));

        if ($this->maintenance->details) {
            $mail->line(__('**Details:** :details', ['details' => $this->maintenance->details]));
        }
        if ($this->maintenance->assignee) {
            $mail->line(__('**Assigned To:** :name', ['name' => $this->maintenance->assignee->name]));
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
            'title' => __('Asset sent for maintenance: :name', ['name' => $this->maintenance->asset?->name]),
        ];
    }
}
