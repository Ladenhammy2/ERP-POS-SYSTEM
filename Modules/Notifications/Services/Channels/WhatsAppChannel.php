<?php

namespace Modules\Notifications\Services\Channels;

use Illuminate\Support\Facades\Http;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfSetting;
use RuntimeException;

/**
 * Generic WhatsApp API sender — configurable endpoint + bearer token.
 *
 * whatsapp_config shape:
 * {
 *   "url": "https://wa.example.com/api/send",
 *   "token": "...",                 // sent as Bearer header
 *   "instance_id": "...",           // optional, appended to extra_params
 *   "instance_param": "instance",   // param carrying instance id
 *   "phone_param": "phone",         // param carrying the recipient
 *   "body_param": "message",        // param carrying the text
 *   "extra_params": {"type": "text"}
 * }
 */
class WhatsAppChannel
{
    public function send(NtfLog $log, NtfSetting $settings): void
    {
        $cfg = $settings->whatsapp_config ?? [];

        if (empty($cfg['url'])) {
            throw new RuntimeException('WhatsApp API URL is not configured.');
        }

        $params = array_merge($cfg['extra_params'] ?? [], [
            $cfg['phone_param'] ?? 'phone' => $log->recipient_address,
            $cfg['body_param'] ?? 'message' => $log->message_body,
        ]);

        if (! empty($cfg['instance_id'])) {
            $params[$cfg['instance_param'] ?? 'instance'] = $cfg['instance_id'];
        }

        $request = Http::timeout(15);
        if (! empty($cfg['token'])) {
            $request = $request->withToken($cfg['token']);
        }

        $response = $request->post($cfg['url'], $params);

        if ($response->failed()) {
            throw new RuntimeException("WhatsApp API HTTP {$response->status()}: {$response->body()}");
        }
    }
}
