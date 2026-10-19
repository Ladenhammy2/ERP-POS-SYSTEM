<?php

namespace Modules\Repair\Services;

use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Models\RepSetting;

/**
 * Repair status-change notifications.
 *
 * The module owns its template text (rep_settings.notify_*); delivery is
 * delegated to the Notifications dispatcher when that module is installed —
 * a guarded container call, so this no-ops cleanly when it is absent.
 *
 * Sanitization (R19): merge-tag values are customer-controlled text. Email
 * bodies are rendered with HTML-escaped values so a name like
 * `<script>` can't inject markup into the mail; SMS/WhatsApp and the
 * subject get raw values (no HTML context) with control characters and
 * newlines stripped — a `\n` in a name can't split an email header.
 */
class RepairNotifier
{
    /**
     * Fire after a job-sheet status change. Reads the per-status
     * notify_customer flag and the company channel toggles.
     */
    public static function statusChanged(RepJobSheet $jobSheet): void
    {
        $jobSheet->loadMissing(['status', 'customer', 'brand', 'deviceModel', 'technician']);

        if (! $jobSheet->status?->notify_customer) {
            return;
        }

        if (! app()->bound('notifications.dispatcher')) {
            return; // Notifications module absent — silent no-op.
        }

        $settings = RepSetting::forCompany($jobSheet->company_id);
        $tags = self::tags($jobSheet);

        $channels = [];
        $bodies = [];

        if ($settings->notify_email_enabled && $jobSheet->customer?->email) {
            $channels[] = 'email';
            $bodies['email'] = self::render($settings->notify_email_body, $tags, true);
        }
        if ($settings->notify_sms_enabled && $jobSheet->customer?->phone) {
            $channels[] = 'sms';
            $bodies['sms'] = self::render($settings->notify_sms_body, $tags);
        }
        if ($settings->notify_whatsapp_enabled && $jobSheet->customer?->phone) {
            $channels[] = 'whatsapp';
            $bodies['whatsapp'] = self::render($settings->notify_whatsapp_body, $tags);
        }
        if ($settings->notify_in_app_enabled) {
            $channels[] = 'in_app';
            $bodies['in_app'] = "Job {$jobSheet->job_sheet_no} → {$jobSheet->status->name}";
        }

        if ($channels === []) {
            return;
        }

        $overrides = [
            'email' => $jobSheet->customer?->email,
            'phone' => $jobSheet->customer?->phone,
            // A rendered subject must stay a single header line.
            'subject' => self::singleLine(self::render($settings->notify_subject, $tags)),
            'bodies' => $bodies,
        ];

        if ($jobSheet->technician_id) {
            $overrides['user_ids'] = [$jobSheet->technician_id];
        }

        try {
            app('notifications.dispatcher')->sendManual('repair_status_update', $jobSheet, $channels, $overrides);
        } catch (\Throwable $e) {
            // Notifications are fire-and-forget — a broken pipeline (missing
            // tables, gateway errors) must never fail a status change.
            report($e);
        }
    }

    /**
     * Tag map for status templates — customer/device/status context. The
     * serial is masked to its last 4 characters: the customer knows their
     * device, and an intercepted SMS shouldn't hand over the full IMEI.
     */
    public static function tags(RepJobSheet $jobSheet): array
    {
        $serial = $jobSheet->serial_imei ?? '';

        return [
            '{job_sheet_no}' => $jobSheet->job_sheet_no,
            '{contact_name}' => $jobSheet->customer?->name ?? 'Customer',
            '{status_name}' => $jobSheet->status?->name ?? '',
            '{device_name}' => trim(($jobSheet->brand?->name ?? '').' '.($jobSheet->deviceModel?->name ?? '')) ?: 'device',
            '{serial_imei}' => mb_strlen($serial) > 4 ? '…'.mb_substr($serial, -4) : $serial,
            '{expected_delivery}' => $jobSheet->expected_delivery_at?->format('Y-m-d') ?? 'TBD',
            '{technician_name}' => $jobSheet->technician?->name ?? '',
            '{business_name}' => \App\Models\Company::withoutGlobalScopes()->find($jobSheet->company_id)?->name ?? '',
        ];
    }

    /**
     * Interpolate allowlisted tags. `$forHtml` escapes every substituted
     * value for the email-HTML context; plain channels keep raw text.
     * Unknown `{tags}` are left untouched — they render literally rather
     * than disappearing or crashing.
     */
    public static function render(?string $template, array $tags, bool $forHtml = false): string
    {
        $values = $forHtml
            ? array_map(fn ($v) => htmlspecialchars(self::stripControl((string) $v), ENT_QUOTES, 'UTF-8'), array_values($tags))
            : array_map(fn ($v) => self::stripControl((string) $v), array_values($tags));

        return str_replace(array_keys($tags), $values, (string) $template);
    }

    /** Strip control characters that could corrupt the payload/channel. */
    private static function stripControl(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
    }

    /** Collapse CR/LF — a subject is a single header line, never a split. */
    private static function singleLine(string $value): string
    {
        return trim((string) preg_replace('/[\r\n]+/', ' ', $value));
    }
}
