<?php

namespace Modules\Notifications\Services\Channels;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Support\DailySummaryEmail;
use Modules\Notifications\Support\DocumentPdf;
use Modules\Notifications\Support\LineChartPng;
use Modules\Notifications\Support\SafeGatewayUrl;

class EmailChannel
{
    /**
     * @throws \Throwable on delivery failure (the job marks the log failed)
     */
    public function send(NtfLog $log, NtfSetting $settings): void
    {
        $mailer = null; // null = the app's default mailer

        if ($settings->email_mode === 'custom' && ! empty($settings->smtp_config['host'])) {
            $cfg = $settings->smtp_config;
            // NTF-01 — the SMTP host is an outbound-connection target:
            // re-resolve at send time so a post-save DNS flip can't
            // point credentials at a metadata/internal endpoint.
            SafeGatewayUrl::assertSafeHost((string) $cfg['host'], 'smtp_config.host');
            Config::set('mail.mailers.ntf_custom', [
                'transport' => 'smtp',
                'host' => $cfg['host'],
                'port' => (int) ($cfg['port'] ?? 587),
                'encryption' => $cfg['encryption'] ?? 'tls',
                'username' => $cfg['username'] ?? null,
                'password' => $cfg['password'] ?? null,
                'timeout' => null,
            ]);
            $mailer = 'ntf_custom';
        }

        // Attach the source document's PDF when one exists (invoice,
        // quotation, proforma, return) — best-effort, never blocks send.
        $attachment = DocumentPdf::forLog($log);

        // Report logs (daily summary) carry a chart spec in the payload —
        // render the PNG here and embed it so `cid:daily-chart` resolves.
        $chartPng = isset($log->payload['chart'])
            ? LineChartPng::render($log->payload['chart'])
            : null;

        Mail::mailer($mailer)->html(
            $log->message_body,
            function ($message) use ($log, $settings, $attachment, $chartPng) {
                $message->to($log->recipient_address)
                    ->subject($log->subject ?? '');

                if ($settings->email_from_address) {
                    $message->from($settings->email_from_address, $settings->email_from_name ?: null);
                }

                if ($chartPng) {
                    $message->embedData($chartPng, DailySummaryEmail::CHART_CID, 'image/png');
                }

                if ($attachment) {
                    $message->attachData($attachment['binary'], $attachment['filename'], [
                        'mime' => 'application/pdf',
                    ]);
                }
            }
        );
    }
}
