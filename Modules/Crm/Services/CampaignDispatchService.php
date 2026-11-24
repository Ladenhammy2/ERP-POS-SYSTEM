<?php

namespace Modules\Crm\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Crm\Models\CrmCampaign;
use Modules\Crm\Models\CrmCampaignLog;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmSetting;

/**
 * Campaign engine — resolves target filters into pending campaign_log
 * rows, then drains them in batches via Mail (email) or a generic HTTP
 * POST gateway (sms). Runs via crm:dispatch-campaigns on schedule.
 */
class CampaignDispatchService
{
    private const BATCH_SIZE = 50;

    /**
     * A contact may receive at most this many campaign messages per day
     * across every campaign — same-day repeat blasts read as spam and
     * burn sender reputation.
     */
    private const DAILY_CONTACT_CAP = 3;

    /**
     * Materialize pending log rows for a campaign's target audience.
     * Idempotent — existing pending/sent recipients are skipped.
     */
    public function enqueue(CrmCampaign $campaign): int
    {
        $contacts = $this->resolveTargets($campaign);

        $alreadyQueued = CrmCampaignLog::withoutGlobalScopes()
            ->where('campaign_id', $campaign->id)
            ->pluck('contact_id')
            ->flip();

        $rows = [];
        foreach ($contacts as $contact) {
            if ($alreadyQueued->has($contact->id)) {
                continue;
            }

            $address = $campaign->campaign_type === 'email' ? $contact->email : $contact->mobile;
            if (! $address) {
                continue;
            }

            $rows[] = [
                'company_id' => $campaign->company_id,
                'campaign_id' => $campaign->id,
                'contact_id' => $contact->id,
                'recipient_address' => $address,
                'delivery_status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if ($rows !== []) {
            CrmCampaignLog::insert($rows);
        }

        return count($rows);
    }

    /**
     * Send the next batch of pending logs for campaigns that are due.
     *
     * @return int number of messages attempted
     */
    public function dispatchPending(): int
    {
        $campaigns = CrmCampaign::withoutGlobalScopes()
            ->whereIn('status', ['scheduled', 'processing'])
            ->where(function ($q) {
                $q->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', now());
            })
            ->get();

        $attempted = 0;

        foreach ($campaigns as $campaign) {
            $campaign->update(['status' => 'processing']);

            $logs = CrmCampaignLog::withoutGlobalScopes()
                ->where('campaign_id', $campaign->id)
                ->where('delivery_status', 'pending')
                ->limit(self::BATCH_SIZE)
                ->get();

            foreach ($logs as $log) {
                // Per-contact daily cap across all campaigns. Marked
                // failed with a machine-readable reason so the delivery
                // record explains the skip and analytics stay honest.
                $sentToday = CrmCampaignLog::withoutGlobalScopes()
                    ->where('contact_id', $log->contact_id)
                    ->where('delivery_status', 'sent')
                    ->whereDate('sent_at', today())
                    ->count();

                if ($sentToday >= self::DAILY_CONTACT_CAP) {
                    $log->update(['delivery_status' => 'failed', 'error_message' => 'frequency_cap']);
                    continue;
                }

                $attempted++;
                $this->send($campaign, $log);
            }

            $remaining = CrmCampaignLog::withoutGlobalScopes()
                ->where('campaign_id', $campaign->id)
                ->where('delivery_status', 'pending')
                ->count();

            if ($remaining === 0) {
                $campaign->update(['status' => 'completed']);
            }
        }

        return $attempted;
    }

    private function resolveTargets(CrmCampaign $campaign): \Illuminate\Support\Collection
    {
        $query = CrmContact::withoutGlobalScopes()
            ->where('company_id', $campaign->company_id)
            ->where('contact_status', '!=', 'inactive')
            // Consent: only opted-in contacts who have not unsubscribed.
            ->where('marketing_opt_in', true)
            ->whereNull('unsubscribed_at');

        $filter = $campaign->target_filter ?? [];

        match ($campaign->target_type) {
            'all_leads' => $query->where('type', 'lead'),
            'all_customers' => $query->whereIn('type', ['customer', 'both']),
            'source_wise' => $query->whereIn('source_id', (array) ($filter['source_ids'] ?? [])),
            'life_stage_wise' => $query->whereIn('life_stage_id', (array) ($filter['life_stage_ids'] ?? [])),
            'custom_group' => $query->whereIn('id', (array) ($filter['contact_ids'] ?? [])),
            default => null,
        };

        return $query->get();
    }

    private function send(CrmCampaign $campaign, CrmCampaignLog $log): void
    {
        try {
            $campaign->campaign_type === 'email'
                ? $this->sendEmail($campaign, $log)
                : $this->sendSms($campaign, $log);

            $log->update(['delivery_status' => 'sent', 'sent_at' => now(), 'error_message' => null]);
        } catch (\Throwable $e) {
            $log->update(['delivery_status' => 'failed', 'error_message' => mb_substr($e->getMessage(), 0, 1000)]);
            Log::warning('CRM campaign send failed', ['log' => $log->id, 'error' => $e->getMessage()]);
        }
    }

    private function sendEmail(CrmCampaign $campaign, CrmCampaignLog $log): void
    {
        $settings = CrmSetting::withoutGlobalScopes()->where('company_id', $campaign->company_id)->first();
        $config = $this->decryptConfig((array) ($settings?->email_gateway_config ?? []));
        $from = $config['from_address'] ?? null;
        $fromName = $config['from_name'] ?? null;
        $unsubscribeUrl = $this->unsubscribeUrl($log);

        $body = $campaign->message_body;
        if ($unsubscribeUrl) {
            $body .= "\n\n---\nYou are receiving this because you opted in to messages from us.\nUnsubscribe: {$unsubscribeUrl}";
        }

        Mail::raw($body, function ($message) use ($campaign, $log, $from, $fromName, $unsubscribeUrl) {
            $message->to($log->recipient_address)
                ->subject($campaign->subject ?? $campaign->name);

            if ($unsubscribeUrl) {
                // List-Unsubscribe lets mail clients show a native opt-out —
                // required by bulk-sender policies (Gmail/Yahoo) and GDPR.
                $message->getSymfonyMessage()->getHeaders()
                    ->addTextHeader('List-Unsubscribe', "<{$unsubscribeUrl}>");
            }

            if ($from) {
                $message->from($from, $fromName);
            }
        });
    }

    private function sendSms(CrmCampaign $campaign, CrmCampaignLog $log): void
    {
        $settings = CrmSetting::withoutGlobalScopes()->where('company_id', $campaign->company_id)->first();
        // Secrets are encrypted at rest (see SettingsController) — decrypt
        // whatever is stored before building the outbound request.
        $config = $this->decryptConfig((array) ($settings?->sms_gateway_config ?? []));
        // The settings UI writes 'endpoint'; direct-API configs use 'url'.
        $url = $config['url'] ?? $config['endpoint'] ?? null;

        if (! $url) {
            throw new \RuntimeException(__('No SMS gateway URL configured in CRM settings.'));
        }

        $message = $campaign->message_body;
        if ($unsubscribeUrl = $this->unsubscribeUrl($log)) {
            $message .= ' '.__('Opt-out: :url', ['url' => $unsubscribeUrl]);
        }

        $payload = [
            'to' => $log->recipient_address,
            'message' => $message,
        ];
        // Configured credentials ride in the POST body so generic gateways
        // that authenticate via api_key/token/sender_id fields work.
        foreach (['api_key', 'api_secret', 'token', 'sender_id'] as $k) {
            if (! empty($config[$k])) {
                $payload[$k] = $config[$k];
            }
        }

        $response = Http::withHeaders((array) ($config['headers'] ?? []))
            ->timeout(15)
            ->post($url, array_merge($payload, (array) ($config['extra_params'] ?? [])));

        if (! $response->successful()) {
            // Gateway bodies echo request params — scrub credential-shaped
            // tokens and bound the excerpt before it lands in a log row.
            $body = mb_substr(preg_replace(
                '/(bearer|token|key|password|secret|authorization)[=: ]\S+/i',
                '$1=***',
                $response->body()
            ), 0, 200);
            throw new \RuntimeException(__('SMS gateway responded :status: :body', ['status' => $response->status(), 'body' => $body]));
        }
    }

    /**
     * Contact for a campaign log row — the model relation applies the
     * company global scope, which is empty in scheduled/console sends.
     */
    private function unsubscribeUrl(CrmCampaignLog $log): ?string
    {
        return CrmContact::withoutGlobalScopes()->find($log->contact_id)?->unsubscribeUrl();
    }

    /**
     * Decrypt Crypt-encrypted values anywhere in a gateway config (one
     * level deep — covers headers/extra_params bags). Plaintext values
     * pass through untouched so legacy rows keep working.
     */
    private function decryptConfig(array $config): array
    {
        foreach ($config as $k => $v) {
            if (is_string($v)) {
                $config[$k] = $this->maybeDecrypt($v);
            } elseif (is_array($v)) {
                $config[$k] = array_map(fn ($x) => is_string($x) ? $this->maybeDecrypt($x) : $x, $v);
            }
        }

        return $config;
    }

    private function maybeDecrypt(string $value): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return $value;
        }
    }
}
