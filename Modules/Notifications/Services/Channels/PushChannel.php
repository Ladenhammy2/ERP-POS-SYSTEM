<?php

namespace Modules\Notifications\Services\Channels;

use Illuminate\Support\Str;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfPushToken;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Support\FcmClient;
use Modules\Notifications\Support\FcmInvalidTokenException;

/**
 * Mobile push channel — fans one log row (recipient_address = user id) out to
 * every device that user has registered. Dead tokens are pruned; the row
 * fails only if no device accepted the message.
 */
class PushChannel
{
    public function __construct(private ?FcmClient $client = null)
    {
        $this->client ??= app(FcmClient::class);
    }

    public function send(NtfLog $log, NtfSetting $settings): void
    {
        $tokens = NtfPushToken::where('user_id', (int) $log->recipient_address)->get();
        if ($tokens->isEmpty()) {
            throw new \RuntimeException(__('Recipient has no registered devices.'));
        }

        $payload = is_array($log->payload) ? $log->payload : [];
        $body = $log->message_body;
        if (! empty($payload['manual']) && ! empty($payload['sent_by'])) {
            $body = "[Sent by {$payload['sent_by']}] " . $body;
        }

        $title = Str::limit(trim(strip_tags((string) ($log->subject ?: config('app.name')))), 120);
        $body = Str::limit(trim(strip_tags((string) $body)), 900);
        $data = [
            'log_id' => $log->id,
            'template_for' => $log->template_for,
            'company_id' => $log->company_id,
            'notifiable_type' => $log->notifiable_type ? class_basename($log->notifiable_type) : null,
            'notifiable_id' => $log->notifiable_id,
            'security' => ! empty($payload['security']) ? '1' : null,
        ];

        $delivered = 0;
        $lastError = null;

        foreach ($tokens as $token) {
            try {
                $this->client->send($token->token, $title, $body, $data);
                $token->forceFill(['last_used_at' => now()])->save();
                $delivered++;
            } catch (FcmInvalidTokenException $e) {
                $token->delete();
                $lastError = $e;
            } catch (\Throwable $e) {
                $lastError = $e;
            }
        }

        if ($delivered === 0) {
            throw new \RuntimeException(__('Push not delivered to any device: :error', ['error' => $lastError?->getMessage() ?? 'unknown error']));
        }
    }
}
