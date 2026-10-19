<?php

namespace Modules\Notifications\Services\Channels;

use Illuminate\Support\Facades\Http;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfSetting;
use RuntimeException;

/**
 * Generic HTTP SMS gateway — posts the message to a configurable endpoint.
 *
 * sms_config shape:
 * {
 *   "url": "https://sms.example.com/send",
 *   "method": "post",                  // post|get
 *   "to_param": "to",                  // query/form param carrying the number
 *   "message_param": "message",        // param carrying the body
 *   "sender_id": "SEHACORE",           // optional static sender id
 *   "sender_param": "from",            // param carrying the sender id
 *   "headers": {"Authorization": "Bearer ..."},
 *   "extra_params": {"route": "4"},    // static extra params
 *   "success_field": "status",         // optional JSON field to check
 *   "success_value": "success"         // value meaning delivered
 * }
 */
class SmsChannel
{
    public function send(NtfLog $log, NtfSetting $settings): void
    {
        $cfg = $settings->sms_config ?? [];

        if (empty($cfg['url'])) {
            throw new RuntimeException('SMS gateway URL is not configured.');
        }

        $params = array_merge($cfg['extra_params'] ?? [], [
            $cfg['to_param'] ?? 'to' => $log->recipient_address,
            $cfg['message_param'] ?? 'message' => $log->message_body,
        ]);

        if (! empty($cfg['sender_id'])) {
            $params[$cfg['sender_param'] ?? 'from'] = $cfg['sender_id'];
        }

        $request = Http::timeout(15);
        foreach (($cfg['headers'] ?? []) as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $response = strtolower($cfg['method'] ?? 'post') === 'get'
            ? $request->get($cfg['url'], $params)
            : $request->post($cfg['url'], $params);

        if ($response->failed()) {
            throw new RuntimeException("SMS gateway HTTP {$response->status()}: {$response->body()}");
        }

        if (! empty($cfg['success_field'])) {
            $value = data_get($response->json(), $cfg['success_field']);
            if ((string) $value !== (string) ($cfg['success_value'] ?? 'success')) {
                throw new RuntimeException('SMS gateway rejected the message: '.$response->body());
            }
        }
    }
}
