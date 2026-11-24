<?php

namespace Modules\Notifications\Services\Channels;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfSetting;

/**
 * In-app channel — writes a row into the shared `notifications` table so
 * the existing bell UI picks it up. `recipient_address` holds the user id.
 */
class InAppChannel
{
    public function send(NtfLog $log, NtfSetting $settings): void
    {
        $payload = is_array($log->payload) ? $log->payload : [];

        // Manual sends are attributed — a bell message that looks like a
        // system alert but came from a colleague must say so.
        $message = $log->message_body;
        if (! empty($payload['manual']) && ! empty($payload['sent_by'])) {
            $message = __('[Sent by :name] ', ['name' => $payload['sent_by']]) . $message;
        }

        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'Modules\\Notifications\\InAppMessage',
            'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => (int) $log->recipient_address,
            'data' => json_encode(array_merge([
                'title' => $log->subject,
                'message' => $message,
                'template_for' => $log->template_for,
                'module' => 'Notifications',
                // The bell's company filter keys off data.company_id —
                // without it the row reads as "user-level" and leaks into
                // the other company's bell (same convention PushChannel).
                'company_id' => $log->company_id,
            ], $payload)),
            // R1 — the real column too (raw inserts bypass the
            // NotificationSent listener that stamps notification->send()s).
            'company_id' => $log->company_id,
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
