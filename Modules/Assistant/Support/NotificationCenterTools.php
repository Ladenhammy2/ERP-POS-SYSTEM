<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Modules\Notifications\Http\Controllers\LogController;
use Modules\Notifications\Http\Controllers\SendController;
use Modules\Notifications\Http\Controllers\SettingController;
use Modules\Notifications\Http\Controllers\TemplateController;
use Modules\Notifications\Support\ContextFactory;

/**
 * Notification Center reads — the admin module's Templates, Settings,
 * delivery Logs and the live message preview. Distinct from the
 * personal bell inbox (my_notifications et al). Every tool replays the
 * page's own controller so the permission tiers, masked gateway output
 * and branch scoping apply verbatim. All responses are plain English —
 * backend codes, template keys and config field names never surface.
 */
trait NotificationCenterTools
{
    private const NOTIFICATION_CENTER_TOOLS = [
        'list_notification_templates' => [
            'description' => 'Notification Center: the message-template catalog — every event the system can notify about (new sale, payment received, return, proforma/quotation sent, monthly statement, purchase order, supplier payment, low stock, expiry alert, daily summary, security alert) with who it goes to, which channels send it (email, SMS, WhatsApp, in-app, push), whether it is switched on, and whether the company customised it. Answers "which customer emails are switched on". Requires notifications.center.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Narrow to templates whose name or event matches, e.g. "sale", "statement"'],
            ],
            'permission' => 'notifications.center',
            'module' => 'Notifications',
            'handler' => 't_list_notification_templates',
        ],
        'notification_settings' => [
            'description' => 'Notification Center: the settings card — whether mail goes through the platform mailer or a custom mail server, the sender name/address, whether the SMS and WhatsApp gateways are configured, the automated-send schedules (low-stock alerts, daily sales summary time, expiry-alert timing and days ahead) and who receives internal alerts. Secrets stay masked exactly like the page. Requires notifications.center.',
            'parameters' => [],
            'permission' => ['notifications.center', 'notifications.manage'],
            'module' => 'Notifications',
            'handler' => 't_notification_settings',
        ],
        'notification_delivery_logs' => [
            'description' => 'Notification Center: the delivery log — every message the system tried to send, with channel (email/SMS/WhatsApp/in-app/push), what it was about, the recipient, subject, when, and whether it delivered, is waiting, or failed (with the reason). Filter by channel, state, what it was about, recipient/subject words or a date window. Branch-restricted viewers see only their own branches, exactly like the page. Requires notifications.logs.',
            'parameters' => [
                'channel' => ['type' => 'string', 'enum' => ['email', 'sms', 'whatsapp', 'in-app', 'push'], 'description' => 'One channel'],
                'status' => ['type' => 'string', 'enum' => ['delivered', 'failed', 'waiting', 'sending'], 'description' => 'delivered = it went out, waiting = queued, sending = being sent now, failed = the attempt failed'],
                'trigger' => ['type' => 'string', 'description' => 'What the message was about — "new sale", "statement", "low stock"'],
                'search' => ['type' => 'string', 'description' => 'Recipient name/address or subject words'],
                'date_from' => ['type' => 'string', 'description' => 'Sent on/after YYYY-MM-DD'],
                'date_to' => ['type' => 'string', 'description' => 'Sent on/before YYYY-MM-DD'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1'],
            ],
            'permission' => ['notifications.logs', 'notifications.manage'],
            'module' => 'Notifications',
            'handler' => 't_notification_delivery_logs',
        ],
        'preview_notification' => [
            'description' => 'Notification Center: render the exact message a document would send — the same live preview the send modal shows. Say what ("new sale", "payment received", "statement", "purchase order", "quotation", "proforma", "return") and which document by its number ("INV-2026-00004", "PO-0001", a customer code or name). Shows the resolved recipient and every channel\'s subject + body in plain text. Read-only — nothing is sent. Requires notifications.send.',
            'parameters' => [
                'trigger' => ['type' => 'string', 'required' => true, 'description' => 'What the message is about — "new sale", "payment received", "statement", "purchase order", "quotation", "proforma", "return", "edited sale"'],
                'document' => ['type' => 'string', 'required' => true, 'description' => 'What the document is — sale/invoice, customer, payment, return, purchase order, purchase payment, proforma, quotation'],
                'ref' => ['type' => 'string', 'required' => true, 'description' => 'The document number or customer code/name, e.g. INV-2026-00004 or CU-0001'],
            ],
            'permission' => 'notifications.send',
            'module' => 'Notifications',
            'handler' => 't_preview_notification',
        ],
        'resend_notification' => [
            'description' => 'Notification Center: re-queue a failed or stale logged message for delivery — the Resend button on the delivery log. Find it by the log number or by recipient/subject words. The page\'s own rails apply and refuse BEFORE any token: a message already queued or being sent cannot be re-queued, one delivered within the last 24 hours refuses, and the resend limit (3) is final. Company and branch-scoped like the log itself. Previews first, then needs confirm_token. Requires notifications.manage.',
            'parameters' => [
                'log' => ['type' => 'string', 'required' => true, 'description' => 'The log number or words matching the recipient/subject — "the failed SMS to Ami"'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'notifications.manage',
            'module' => 'Notifications',
            'handler' => 't_resend_notification',
        ],
        'send_notification' => [
            'description' => 'Notification Center: send a REAL templated message against a document — the Send modal. Say what ("new sale", "statement", "payment received"), which document (invoice/PO/customer code), and the channels ("email", "sms", "whatsapp", "in-app", "push"). Without the separate override permission the message goes to the document\'s own contact exactly as the template renders it — that is the safe path; changing the recipient (email/phone/in-app names), subject or body needs notifications.override and refuses without it. Real messages go out through the company gateway, rate-limited and audited. Previews first, then needs confirm_token. Requires notifications.send.',
            'parameters' => [
                'trigger' => ['type' => 'string', 'required' => true, 'description' => 'What the message is about — "new sale", "statement", "payment received", "purchase order", "quotation", "proforma", "return"'],
                'document' => ['type' => 'string', 'required' => true, 'description' => 'What the document is — sale/invoice, customer, payment, return, purchase order, purchase payment, proforma, quotation'],
                'ref' => ['type' => 'string', 'required' => true, 'description' => 'The document number or customer code/name'],
                'channels' => ['type' => 'string', 'required' => true, 'description' => 'How to send — "email", "sms", "whatsapp", "in-app", "push" or several like "email and sms"'],
                'email' => ['type' => 'string', 'description' => 'OVERRIDE — a different email recipient (needs notifications.override)'],
                'phone' => ['type' => 'string', 'description' => 'OVERRIDE — a different phone recipient (needs notifications.override)'],
                'subject' => ['type' => 'string', 'description' => 'OVERRIDE — a different subject (needs notifications.override)'],
                'body' => ['type' => 'string', 'description' => 'OVERRIDE — a different message body, applied to every chosen channel (needs notifications.override)'],
                'notify' => ['type' => 'string', 'description' => 'OVERRIDE — staff names to receive the in-app copy, comma separated (needs notifications.override)'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'notifications.send',
            'module' => 'Notifications',
            'handler' => 't_send_notification',
        ],
        'update_notification_template' => [
            'description' => 'Notification Center: edit one message template — its email subject/body, SMS/WhatsApp/in-app bodies, which channels auto-send, and its on/off switch. Find the event by friendly words ("new sale", "statement", "low stock"). Tags like {invoice_no} are kept as-is — the page shows the available tags per event. Switching a template OFF stops its automatic sends everywhere. Company-level only — branch-restricted managers cannot rewrite company messages. Previews first, then needs confirm_token. Requires notifications.manage.',
            'parameters' => [
                'trigger' => ['type' => 'string', 'required' => true, 'description' => 'Which message — "new sale", "statement", "purchase order", "low stock"…'],
                'email_subject' => ['type' => 'string'],
                'email_body' => ['type' => 'string'],
                'sms_body' => ['type' => 'string'],
                'whatsapp_body' => ['type' => 'string'],
                'in_app_title' => ['type' => 'string'],
                'in_app_body' => ['type' => 'string'],
                'auto_send' => ['type' => 'string', 'description' => 'Which channels auto-send as a set — "email, in-app" turns exactly those on and the rest off'],
                'is_active' => ['type' => 'boolean', 'description' => 'false switches the whole event off — automatic sends skip it'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'notifications.manage',
            'module' => 'Notifications',
            'handler' => 't_update_notification_template',
        ],
        'update_notification_settings' => [
            'description' => 'Notification Center: the safe settings — the automated-send schedules (low-stock alerts hourly/daily/weekly/off, the daily-summary time or off, expiry alerts schedule and how many days ahead) and who receives internal alerts (staff names). Gateway connections and credentials (mail server, SMS/WhatsApp endpoints, passwords, tokens) are never read or changed through chat — those stay on the page. Company-level only. Previews first, then needs confirm_token. Requires notifications.manage.',
            'parameters' => [
                'low_stock_alerts' => ['type' => 'string', 'enum' => ['hourly', 'daily', 'weekly', 'off'], 'description' => 'How often low-stock alerts go out'],
                'daily_summary' => ['type' => 'string', 'description' => 'Time the daily sales summary goes out, H:i — or "off"'],
                'expiry_alerts' => ['type' => 'string', 'enum' => ['hourly', 'daily', 'weekly', 'off'], 'description' => 'How often batch-expiry alerts go out'],
                'expiry_days' => ['type' => 'integer', 'description' => 'How many days ahead expiry alerts look, 1-365'],
                'recipients' => ['type' => 'string', 'description' => 'Staff names who get internal alerts, comma separated — replaces the whole list; "none" clears it'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'notifications.manage',
            'module' => 'Notifications',
            'handler' => 't_update_notification_settings',
        ],
    ];

    // ------------------------------------------------------------------
    // Handlers
    // ------------------------------------------------------------------

    private function t_list_notification_templates(array $a, $user): array
    {
        $res = $this->callSalesEndpoint(fn () => app(TemplateController::class)->index());
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        if (($search = mb_strtolower(trim((string) ($a['search'] ?? '')))) !== '') {
            $rows = $rows->filter(fn ($t) => str_contains(mb_strtolower($t['label'] ?? ''), $search)
                || str_contains(mb_strtolower($t['template_for'] ?? ''), str_replace(' ', '_', $search)))->values();
        }

        $channels = fn ($t) => collect([
            'email' => 'email', 'sms' => 'SMS', 'whatsapp' => 'WhatsApp',
            'in_app' => 'in-app', 'push' => 'push',
        ])->filter(fn ($label, $key) => ! empty($t['auto_send_' . $key]))->values()->implode(', ');

        return [
            'summary' => $rows->isEmpty()
                ? 'No notification templates match that — the center covers sale/payment/return documents, statements, purchase orders, stock and security alerts.'
                : $rows->count() . ' message template(s): ' . $rows->where('is_active')->count() . ' switched on, '
                    . $rows->filter(fn ($t) => $t['id'] !== null)->count() . ' customised.',
            'table' => self::tbl(
                [$this->col('name', 'Message'), $this->col('to', 'Goes to'), $this->col('state', 'State'),
                    $this->col('channels', 'Sends via'), $this->col('source', 'Source')],
                $rows->map(fn ($t) => [
                    'name' => $t['label'],
                    'to' => $this->ntfAudience($t['audience'] ?? ''),
                    'state' => ! empty($t['is_active']) ? 'on' : 'off',
                    'channels' => ($c = $channels($t)) !== '' ? $c : 'none',
                    'source' => $t['id'] !== null ? 'customised' : 'built-in default',
                ])->all()
            ),
        ];
    }

    private function t_notification_settings(array $a, $user): array
    {
        $req = $this->ntfRequest([], $user);
        $res = $this->callSalesEndpoint(fn () => app(SettingController::class)->show($req));
        if (is_array($res)) {
            return $res;
        }
        $payload = $res->getData(true);
        $s = $payload['data'] ?? [];

        // Gateways — describe configured/not, never echo secrets (the page
        // masks them; we go further and never repeat the masked values).
        $smtp = $s['smtp_config'] ?? [];
        $customMail = ($s['email_mode'] ?? 'system') === 'custom' && ! empty($smtp['host']);
        $mail = $customMail
            ? 'your own mail server at ' . $smtp['host']
                . (! empty($smtp['port']) ? ':' . $smtp['port'] : '')
                . (! empty($smtp['encryption']) && $smtp['encryption'] !== 'none' ? ' (' . strtoupper($smtp['encryption']) . ')' : ' (unencrypted)')
            : 'the platform mailer';
        $sms = ! empty(($s['sms_config'] ?? [])['url']) ? 'configured' : 'not configured';
        $wa = ! empty(($s['whatsapp_config'] ?? [])['url']) ? 'configured' : 'not configured';
        $from = trim(($s['email_from_name'] ?? '') . ' ' . ($s['email_from_address'] ? '<' . $s['email_from_address'] . '>' : ''));

        $schedules = [
            'Low-stock alerts: ' . $this->ntfSchedule($s['low_stock_schedule'] ?? 'off'),
            'Daily sales summary: ' . (! empty($s['daily_summary_time']) ? 'every day at ' . $s['daily_summary_time'] : 'off'),
            'Expiry alerts: ' . $this->ntfSchedule($s['expiry_alert_schedule'] ?? 'off')
                . (! empty($s['expiry_alert_days']) ? ' — items expiring within ' . $s['expiry_alert_days'] . ' day(s)' : ''),
        ];

        $recipientIds = (array) ($s['internal_recipient_ids'] ?? []);
        $dir = collect($payload['internal_users'] ?? [])->keyBy('id');
        if ($dir->isNotEmpty()) {
            $names = collect($recipientIds)->map(fn ($id) => $dir[$id]['name'] ?? null)->filter()->values();
            $recipients = $names->isEmpty()
                ? 'nobody — internal alerts go to no one'
                : implode(', ', $names->all());
        } else {
            $recipients = count($recipientIds) . ' staff member(s) (names need the manage permission to view)';
        }

        return [
            'summary' => "Email goes out through {$mail}" . ($from !== '' ? " as {$from}" : '') . ". "
                . "SMS gateway: {$sms}. WhatsApp gateway: {$wa}. " . implode('. ', $schedules) . '.',
            'data' => [
                'mail' => $customMail ? 'own mail server (' . $smtp['host'] . ')' : 'platform mailer',
                'sender' => $from !== '' ? $from : 'not set',
                'sms_gateway' => $sms,
                'whatsapp_gateway' => $wa,
                'low_stock_alerts' => $this->ntfSchedule($s['low_stock_schedule'] ?? 'off'),
                'daily_summary' => ! empty($s['daily_summary_time']) ? 'every day at ' . $s['daily_summary_time'] : 'off',
                'expiry_alerts' => $this->ntfSchedule($s['expiry_alert_schedule'] ?? 'off'),
                'expiry_lookahead_days' => $s['expiry_alert_days'] ?? null,
                'internal_alert_recipients' => $recipients,
            ],
        ];
    }

    private function t_notification_delivery_logs(array $a, $user): array
    {
        [$params, $err] = $this->ntfLogParams($a);
        if ($err) {
            return $err;
        }
        $req = $this->ntfRequest($params, $user);
        $res = $this->callSalesEndpoint(fn () => app(LogController::class)->index($req));
        if (is_array($res)) {
            return $res;
        }
        $p = $res->getData(true);
        $rows = collect($p['data'] ?? []);

        if ($rows->isEmpty()) {
            return ['summary' => 'No delivery-log rows match — widen the filters or the date window.'];
        }

        return [
            'summary' => ($p['total'] ?? $rows->count()) . ' logged message(s)'
                . ' — ' . $rows->where('status', 'failed')->count() . ' failed, '
                . $rows->where('status', 'sent')->count() . ' delivered on this page'
                . (($p['last_page'] ?? 1) > 1 ? " (page {$p['current_page']} of {$p['last_page']})" : '') . '.',
            'table' => self::tbl(
                [$this->col('when', 'When'), $this->col('channel', 'Channel'), $this->col('about', 'About'),
                    $this->col('to', 'To'), $this->col('subject', 'Subject'), $this->col('state', 'State')],
                $rows->map(fn ($r) => [
                    'when' => (string) ($r['created_at'] ?? ''),
                    'channel' => $this->ntfChannel($r['channel'] ?? ''),
                    'about' => $this->ntfTriggerLabel($r['template_for'] ?? ''),
                    'to' => $r['recipient_name'] ?: ($r['recipient_address'] ?? '—'),
                    'subject' => $r['subject'] ?? '—',
                    'state' => $this->ntfLogState($r),
                ])->all()
            ),
        ];
    }

    private function t_preview_notification(array $a, $user): array
    {
        [$trigger, $err] = $this->ntfTriggerFind(trim((string) ($a['trigger'] ?? '')));
        if ($err) {
            return $err;
        }
        [$type, $err] = $this->ntfDocTypeFind(trim((string) ($a['document'] ?? '')));
        if ($err) {
            return $err;
        }

        $allowed = ContextFactory::TRIGGER_DOCUMENTS[$trigger] ?? [];
        if ($allowed === []) {
            return ['summary' => "'{$this->ntfTriggerLabel($trigger)}' only ever goes out on its own schedule — there is no document to preview it against."];
        }
        if (! in_array($type, $allowed, true)) {
            $accepts = implode(', ', array_map(fn ($t) => 'a ' . $this->ntfDocLabel($t), $allowed));
            return ['summary' => "The '{$this->ntfTriggerLabel($trigger)}' message cannot be sent against {$this->ntfDocLabel($type)} — it accepts {$accepts}."];
        }

        [$model, $err] = $this->ntfDocFind($type, trim((string) ($a['ref'] ?? '')));
        if ($err) {
            return $err;
        }

        $req = $this->ntfRequest([
            'trigger' => $trigger,
            'document_type' => $type,
            'document_id' => $model->getKey(),
        ], $user);
        $res = $this->callSalesEndpoint(fn () => app(SendController::class)->preview($req));
        if (is_array($res)) {
            return $res;
        }
        $p = $res->getData(true);

        $rec = $p['recipient'] ?? [];
        $to = trim(collect([$rec['name'] ?? null, $rec['email'] ?? null, $rec['phone'] ?? null])->filter()->implode(' / '));
        $tpl = $p['template'] ?? null;
        $off = $tpl && empty($tpl['is_active']) ? ' Note: this template is currently switched OFF — automatic sends skip it.' : '';

        $parts = [];
        foreach (($p['bodies'] ?? []) as $channel => $b) {
            $subject = trim((string) ($b['subject'] ?? ''));
            $body = trim((string) ($b['body'] ?? ''));
            if ($body === '' && $subject === '') {
                continue;
            }
            $body = trim(preg_replace('/\s+/', ' ', strip_tags($body)));
            $parts[$this->ntfChannel($channel)] = ($subject !== '' ? "{$subject} — " : '') . mb_substr($body, 0, 400);
        }
        if (! $parts) {
            return ['summary' => "The '{$this->ntfTriggerLabel($trigger)}' template has no message content yet for {$this->ntfDocLabel($type)} '{$this->ntfDocRef($type, $model)}' — edit the template on the Notification Center page first."];
        }

        return [
            'summary' => "Preview of '{$this->ntfTriggerLabel($trigger)}' for {$this->ntfDocLabel($type)} '{$this->ntfDocRef($type, $model)}'"
                . ($to !== '' ? " — addressed to {$to}" : ' — the document has no contact on file for external channels')
                . ". Rendered for " . count($parts) . ' channel(s). Nothing was sent.' . $off,
            'data' => array_merge(['to' => $to !== '' ? $to : 'no contact on file'], $parts),
        ];
    }

    // ------------------------------------------------------------------
    // Writes — resend + manual send (preview → confirm_token)
    // ------------------------------------------------------------------

    private function t_resend_notification(array $a, $user): array
    {
        [$log, $err] = $this->ntfLogFind($a, $user);
        if ($err) {
            return $err;
        }

        // The controller's guards, refused BEFORE a token exists.
        if (in_array($log->status, ['queued', 'sending'], true)) {
            return ['summary' => 'That message is already queued for delivery — wait for the current attempt to finish.'];
        }
        if ($log->status === 'sent' && $log->created_at->gt(now()->subHours(24))) {
            return ['summary' => 'That message was delivered less than a day ago — resend is only for failed or stale deliveries.'];
        }
        if ((int) $log->resend_count >= 3) {
            return ['summary' => 'That message has already been resent 3 times — the limit. Investigate the delivery failure (notification_delivery_logs shows the error) instead of resending again.'];
        }

        $to = $log->recipient_name ?: $log->recipient_address;
        $what = "re-queue the {$this->ntfChannel($log->channel)} message '{$log->subject}' to {$to} for delivery (attempt " . ((int) $log->resend_count + 1) . " of 3) — it goes out for real through the company gateway; a log entry is written";
        $scope = 'ntfresend:' . $log->id;
        if (! self::confirmTokenValid($a, 'resend_notification', $scope, $user)) {
            return $this->ntfPreview($a, $user, 'resend_notification', $scope, $what);
        }

        $req = $this->ntfRequest([], $user);
        $res = $this->callSalesEndpoint(fn () => app(LogController::class)->resend($req, $log));
        if (is_array($res)) {
            return $res;
        }

        return ['summary' => "Re-queued — the {$this->ntfChannel($log->channel)} message to {$to} is on its way again. Watch the delivery log (notification_delivery_logs) for the result."];
    }

    /**
     * Resolve one logged message in scope — by number or recipient/subject
     * words. The company scope is the model's own; the branch slice mirrors
     * the log page (restricted viewers only reach their own branches).
     */
    private function ntfLogFind(array $a, $user): array
    {
        $ref = trim((string) ($a['log'] ?? ''));
        if ($ref === '') {
            return [null, ['summary' => 'Which logged message? Give its number, or the recipient/subject — e.g. "the failed SMS to Ami".']];
        }

        $q = \Modules\Notifications\Models\NtfLog::query()->orderByDesc('id');
        $accessible = $user->accessibleBranchIds((int) session('current_company_id'));
        if ($accessible !== null) {
            $q->whereIn('branch_id', $accessible ?: [0]);
        }

        if (ctype_digit($ref)) {
            $log = (clone $q)->find((int) $ref);
            return $log
                ? [$log, null]
                : [null, ['summary' => "No logged message #{$ref} in your scope — notification_delivery_logs lists what is actually there."]];
        }

        $candidates = $q->where(function ($w) use ($ref) {
            $w->where('recipient_name', 'like', "%{$ref}%")
                ->orWhere('recipient_address', 'like', "%{$ref}%")
                ->orWhere('subject', 'like', "%{$ref}%");
        })->limit(8)->get();

        if ($candidates->isEmpty()) {
            return [null, ['summary' => "No logged message matching '{$ref}' — check the delivery log (notification_delivery_logs) for what was actually attempted."]];
        }
        if ($candidates->count() > 1) {
            $names = $candidates->map(fn ($l) => "#{$l->id} {$this->ntfChannel($l->channel)} to " . ($l->recipient_name ?: $l->recipient_address) . " ({$this->ntfLogState($l)})")->implode('; ');
            return [null, ['summary' => "Several logged messages match '{$ref}' — {$names}. Which one?"]];
        }
        return [$candidates->first(), null];
    }

    private function t_send_notification(array $a, $user): array
    {
        [$trigger, $err] = $this->ntfTriggerFind(trim((string) ($a['trigger'] ?? '')));
        if ($err) {
            return $err;
        }
        [$type, $err] = $this->ntfDocTypeFind(trim((string) ($a['document'] ?? '')));
        if ($err) {
            return $err;
        }
        $allowed = ContextFactory::TRIGGER_DOCUMENTS[$trigger] ?? [];
        if ($allowed === []) {
            return ['summary' => "'{$this->ntfTriggerLabel($trigger)}' only ever goes out on its own schedule — it cannot be sent manually against a document."];
        }
        if (! in_array($type, $allowed, true)) {
            $accepts = implode(', ', array_map(fn ($t) => 'a ' . $this->ntfDocLabel($t), $allowed));
            return ['summary' => "The '{$this->ntfTriggerLabel($trigger)}' message cannot be sent against {$this->ntfDocLabel($type)} — it accepts {$accepts}."];
        }
        [$model, $err] = $this->ntfDocFind($type, trim((string) ($a['ref'] ?? '')));
        if ($err) {
            return $err;
        }

        [$channels, $err] = $this->ntfChannels($a['channels'] ?? '');
        if ($err) {
            return $err;
        }

        // The override tier — changing recipient/subject/body or picking
        // in-app staff needs notifications.override, exactly like the page.
        $overrides = array_filter([
            'email' => trim((string) ($a['email'] ?? '')) ?: null,
            'phone' => trim((string) ($a['phone'] ?? '')) ?: null,
            'subject' => trim((string) ($a['subject'] ?? '')) ?: null,
        ]);
        $body = trim((string) ($a['body'] ?? ''));
        $notifyRef = trim((string) ($a['notify'] ?? ''));
        if (($overrides !== [] || $body !== '' || $notifyRef !== '')
            && ! ($user->isAdmin() || $user->hasPermission('notifications.override'))) {
            return ['summary' => 'Changing the recipient, subject, body or in-app recipients needs the separate notifications.override permission — leave those out to send the template message to the document\'s own contact.'];
        }

        $userIds = [];
        if ($notifyRef !== '') {
            [$userIds, $err] = $this->ntfStaffIds($notifyRef, $user);
            if ($err) {
                return $err;
            }
        }
        if ($body !== '') {
            $overrides['bodies'] = array_fill_keys($channels, $body);
        }

        // Render the preview so the confirmation names the real recipient.
        $service = app(\Modules\Notifications\Services\DispatchService::class);
        $preview = $service->preview($trigger, $model);
        $rec = $preview['recipient'] ?? [];
        $to = trim(collect([$rec['name'] ?? null, $rec['email'] ?? null, $rec['phone'] ?? null])->filter()->implode(' / '));
        $channelsText = implode(' + ', array_map(fn ($c) => $this->ntfChannel($c), $channels));
        $addr = ! empty($overrides['email']) ? $overrides['email']
            : (! empty($overrides['phone']) ? $overrides['phone'] : ($to !== '' ? $to : 'the document\'s contact'));

        $what = "send '{$this->ntfTriggerLabel($trigger)}' for {$this->ntfDocLabel($type)} '{$this->ntfDocRef($type, $model)}' to {$addr} by {$channelsText} — a REAL message goes out through the company gateway and is logged"
            . ($overrides !== [] ? ' (with overridden ' . implode('/', array_keys(array_diff_key($overrides, ['bodies' => 1]))) . ')' : '');
        $scope = 'ntfsend:' . md5(json_encode([$trigger, $type, $model->getKey(), $channels, $overrides, $userIds]));
        if (! self::confirmTokenValid($a, 'send_notification', $scope, $user)) {
            return $this->ntfPreview($a, $user, 'send_notification', $scope, $what);
        }

        $req = $this->ntfRequest([
            'trigger' => $trigger,
            'document_type' => $type,
            'document_id' => $model->getKey(),
            'channels' => $channels,
            'email' => $overrides['email'] ?? null,
            'phone' => $overrides['phone'] ?? null,
            'subject' => $overrides['subject'] ?? null,
            'bodies' => $overrides['bodies'] ?? [],
            'user_ids' => $userIds,
        ], $user);
        $res = $this->callSalesEndpoint(fn () => app(SendController::class)->send($req));
        if (is_array($res)) {
            return $res;
        }
        $count = count($res->getData(true)['log_ids'] ?? []);

        return ['summary' => "Sent — {$count} message(s) queued for delivery to {$addr} by {$channelsText}. Watch the delivery log (notification_delivery_logs) for the result."];
    }

    /** Words ("email and sms") → channel codes the controller accepts. */
    private function ntfChannels($raw): array
    {
        $text = is_array($raw) ? implode(' ', $raw) : (string) $raw;
        $text = mb_strtolower(str_replace(['-', ' and ', ',', '+'], ['_', ' ', ' ', ' '], $text));
        $map = ['email' => 'email', 'sms' => 'sms', 'whatsapp' => 'whatsapp', 'in_app' => 'in_app', 'push' => 'push'];
        $channels = [];
        foreach (preg_split('/\s+/', trim($text)) as $w) {
            if ($w === '') {
                continue;
            }
            if (! isset($map[$w])) {
                return [[], ['summary' => "'{$w}' is not a channel — choose from email, sms, whatsapp, in-app and push."]];
            }
            $channels[] = $map[$w];
        }
        $channels = array_values(array_unique($channels));
        return $channels === []
            ? [[], ['summary' => 'How should it go out — email, sms, whatsapp, in-app or push?']]
            : [$channels, null];
    }

    /** Comma-separated staff names → user ids inside this company. */
    private function ntfStaffIds(string $ref, $user): array
    {
        $cid = (int) session('current_company_id');
        $ids = [];
        $misses = [];
        foreach (array_filter(array_map('trim', explode(',', $ref))) as $name) {
            $found = \App\Models\User::withoutGlobalScopes()
                ->where(function ($q) use ($cid) {
                    $q->whereHas('companies', fn ($c) => $c->where('companies.id', $cid))
                        ->orWhereHas('branches', fn ($b) => $b->where('branches.company_id', $cid));
                })
                ->where(fn ($q) => $q->where('name', 'like', "%{$name}%")->orWhere('email', 'like', "%{$name}%"))
                ->orderBy('name')->limit(3)->get();
            if ($found->isEmpty()) {
                $misses[] = $name;
            } elseif ($found->count() > 1) {
                return [null, ['summary' => "'{$name}' matches several people — " . $found->map(fn ($u) => $u->name)->implode(', ') . '. Which one?']];
            } else {
                $ids[] = $found->first()->id;
            }
        }
        if ($misses) {
            return [null, ['summary' => 'No staff member matching ' . implode(', ', $misses) . ' in this company.']];
        }
        return [array_values(array_unique($ids)), null];
    }

    private function t_update_notification_template(array $a, $user): array
    {
        // Company-level gate, mirrored — templates drive every
        // customer-facing message company-wide; restricted holders read
        // but never rewrite them.
        if ($user->accessibleBranchIds((int) session('current_company_id')) !== null) {
            return ['summary' => 'Message templates are company-wide — your account is limited to specific branches, so template edits need a company-level manager.'];
        }

        [$trigger, $err] = $this->ntfTriggerFind(trim((string) ($a['trigger'] ?? '')));
        if ($err) {
            return $err;
        }

        $fields = [];
        foreach (['email_subject', 'email_body', 'sms_body', 'whatsapp_body', 'in_app_title', 'in_app_body'] as $f) {
            if (array_key_exists($f, $a) && trim((string) $a[$f]) !== '') {
                $fields[$f] = (string) $a[$f];
            }
        }
        if (($auto = trim((string) ($a['auto_send'] ?? ''))) !== '') {
            [$chans, $cerr] = $this->ntfChannels($auto);
            if ($cerr) {
                return $cerr;
            }
            foreach (['email', 'sms', 'whatsapp', 'in_app', 'push'] as $c) {
                $fields['auto_send_' . $c] = in_array($c, $chans, true);
            }
        }
        if (array_key_exists('is_active', $a)) {
            $fields['is_active'] = (bool) $a['is_active'];
        }
        if ($fields === []) {
            return ['summary' => 'Nothing to change — pass a subject/body, the auto-send channels, or is_active to switch the event on or off.'];
        }

        $changes = [];
        $names = [
            'email_subject' => 'the email subject', 'email_body' => 'the email body',
            'sms_body' => 'the SMS body', 'whatsapp_body' => 'the WhatsApp body',
            'in_app_title' => 'the in-app title', 'in_app_body' => 'the in-app body',
            'is_active' => 'its on/off switch',
        ];
        foreach ($fields as $f => $v) {
            $changes[] = str_starts_with($f, 'auto_send_')
                ? 'auto-send by ' . $this->ntfChannel(substr($f, 10)) . ' ' . ($v ? 'ON' : 'OFF')
                : ($names[$f] ?? $f) . ($f === 'is_active' ? ' to ' . ($v ? 'ON' : 'OFF — automatic sends stop everywhere') : '');
        }
        $what = "update the '{$this->ntfTriggerLabel($trigger)}' template — " . implode('; ', $changes) . '; every future send uses the new content; a log entry is written';
        $scope = 'ntftpl:' . md5($trigger . '|' . json_encode($fields));
        if (! self::confirmTokenValid($a, 'update_notification_template', $scope, $user)) {
            return $this->ntfPreview($a, $user, 'update_notification_template', $scope, $what);
        }

        $req = Request::create('', 'PUT', $fields);
        $req->setUserResolver(fn () => $user);
        $res = $this->callSalesEndpoint(fn () => app(TemplateController::class)->update($req, $trigger));
        if (is_array($res)) {
            return $res;
        }

        return ['summary' => "Saved — the '{$this->ntfTriggerLabel($trigger)}' template is updated" . (isset($fields['is_active']) && ! $fields['is_active'] ? ' and switched OFF' : '') . '.'];
    }

    private function t_update_notification_settings(array $a, $user): array
    {
        if ($user->accessibleBranchIds((int) session('current_company_id')) !== null) {
            return ['summary' => 'Notification settings are company-wide — your account is limited to specific branches, so changes need a company-level manager.'];
        }

        $fields = [];
        $changes = [];
        if (($v = mb_strtolower(trim((string) ($a['low_stock_alerts'] ?? '')))) !== '') {
            if (! in_array($v, ['hourly', 'daily', 'weekly', 'off'], true)) {
                return ['summary' => 'Low-stock alerts run hourly, daily, weekly or off.'];
            }
            $fields['low_stock_schedule'] = $v;
            $changes[] = 'low-stock alerts ' . $this->ntfSchedule($v);
        }
        if (($v = trim((string) ($a['daily_summary'] ?? ''))) !== '') {
            if (mb_strtolower($v) === 'off') {
                $fields['daily_summary_time'] = null;
                $changes[] = 'daily sales summary off';
            } elseif (preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $v)) {
                $fields['daily_summary_time'] = strlen($v) === 4 ? '0' . $v : $v;
                $changes[] = 'daily sales summary at ' . $fields['daily_summary_time'];
            } else {
                return ['summary' => "Give the summary time as HH:MM (24-hour) or 'off' — '{$v}' is not a time."];
            }
        }
        if (($v = mb_strtolower(trim((string) ($a['expiry_alerts'] ?? '')))) !== '') {
            if (! in_array($v, ['hourly', 'daily', 'weekly', 'off'], true)) {
                return ['summary' => 'Expiry alerts run hourly, daily, weekly or off.'];
            }
            $fields['expiry_alert_schedule'] = $v;
            $changes[] = 'expiry alerts ' . $this->ntfSchedule($v);
        }
        if (($v = $a['expiry_days'] ?? null) !== null && $v !== '') {
            $days = (int) $v;
            if ($days < 1 || $days > 365) {
                return ['summary' => 'The expiry look-ahead is 1 to 365 days.'];
            }
            $fields['expiry_alert_days'] = $days;
            $changes[] = "expiry alerts look {$days} day(s) ahead";
        }
        if (($v = trim((string) ($a['recipients'] ?? ''))) !== '') {
            if (mb_strtolower($v) === 'none') {
                $fields['internal_recipient_ids'] = [];
                $changes[] = 'internal alerts go to nobody';
            } else {
                [$ids, $e] = $this->ntfStaffIds($v, $user);
                if ($e) {
                    return $e;
                }
                $fields['internal_recipient_ids'] = $ids;
                $changes[] = 'internal alerts go to ' . $v;
            }
        }
        if ($fields === []) {
            return ['summary' => 'Nothing to change — pass a schedule (low_stock_alerts, daily_summary, expiry_alerts), expiry_days, or recipients. Gateway connections and credentials stay on the page.'];
        }

        $what = 'update notification settings — ' . implode('; ', $changes) . '; a log entry is written';
        $scope = 'ntfset:' . md5(json_encode($fields));
        if (! self::confirmTokenValid($a, 'update_notification_settings', $scope, $user)) {
            return $this->ntfPreview($a, $user, 'update_notification_settings', $scope, $what);
        }

        $req = Request::create('', 'PUT', $fields);
        $req->setUserResolver(fn () => $user);
        $res = $this->callSalesEndpoint(fn () => app(SettingController::class)->update($req));
        if (is_array($res)) {
            return $res;
        }

        return ['summary' => 'Saved — notification settings updated: ' . implode('; ', $changes) . '.'];
    }

    private function ntfPreview(array $a, $user, string $tool, string $scope, string $what): array
    {
        return [
            'summary' => "PREVIEW ONLY — nothing sent yet: {$what}. Show this, ask the user to confirm, then call again with confirm_token.",
            'data' => [
                'awaiting_confirmation' => true,
                'token_rejected' => ! empty($a['confirm_token']),
                'confirm_token' => $this->ntfPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                'expires_minutes' => 10,
            ],
        ];
    }

    private function ntfPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        \Illuminate\Support\Facades\Cache::put('assist-ntfc-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingNotificationCenterConfirmation($user): ?array
    {
        $pending = \Illuminate\Support\Facades\Cache::get('assist-ntfc-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = \Illuminate\Support\Facades\Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function ntfRequest(array $params, $user): Request
    {
        $req = Request::create('', 'GET', $params);
        $req->setUserResolver(fn () => $user);
        return $req;
    }

    private function ntfAudience(string $audience): string
    {
        return ['customer' => 'the customer', 'supplier' => 'the supplier', 'internal' => 'staff'][$audience] ?? 'recipients';
    }

    private function ntfChannel(string $channel): string
    {
        return ['email' => 'email', 'sms' => 'SMS', 'whatsapp' => 'WhatsApp', 'in_app' => 'in-app message', 'push' => 'push notification'][$channel] ?? 'message';
    }

    private function ntfSchedule(string $schedule): string
    {
        return ['hourly' => 'every hour', 'daily' => 'once a day', 'weekly' => 'once a week', 'off' => 'off'][$schedule] ?? $schedule;
    }

    private function ntfTriggerLabel(string $key): string
    {
        return ContextFactory::TRIGGERS[$key]['label'] ?? ($key === '_test' ? 'test message' : 'a message');
    }

    private function ntfLogState(object|array $r): string
    {
        $r = (array) $r;
        $state = [
            'queued' => 'waiting to send',
            'sending' => 'sending now',
            'sent' => 'delivered',
            'failed' => 'failed' . (! empty($r['error_message']) ? ' — ' . mb_substr($r['error_message'], 0, 80) : ''),
        ][$r['status'] ?? ''] ?? 'logged';
        if (($r['resend_count'] ?? 0) > 0) {
            $state .= ' (resent ' . (int) $r['resend_count'] . 'x)';
        }
        return $state;
    }

    private function ntfLogParams(array $a): array
    {
        $params = [];
        if (($ch = mb_strtolower(trim((string) ($a['channel'] ?? '')))) !== '') {
            $map = ['email' => 'email', 'sms' => 'sms', 'whatsapp' => 'whatsapp', 'in-app' => 'in_app', 'in app' => 'in_app', 'push' => 'push'];
            if (! isset($map[$ch])) {
                return [[], ['summary' => "Channel should be email, sms, whatsapp, in-app or push — '{$ch}' is not one."]];
            }
            $params['channel'] = $map[$ch];
        }
        if (($st = mb_strtolower(trim((string) ($a['status'] ?? '')))) !== '') {
            $map = ['delivered' => 'sent', 'sent' => 'sent', 'failed' => 'failed', 'waiting' => 'queued',
                'queued' => 'queued', 'pending' => 'queued', 'sending' => 'sending'];
            if (! isset($map[$st])) {
                return [[], ['summary' => "State should be delivered, failed, waiting or sending — '{$st}' is not one."]];
            }
            $params['status'] = $map[$st];
        }
        if (($tr = trim((string) ($a['trigger'] ?? ''))) !== '') {
            [$key, $err] = $this->ntfTriggerFind($tr);
            if ($err) {
                return [[], $err];
            }
            $params['template_for'] = $key;
        }
        foreach (['search', 'date_from', 'date_to', 'page'] as $k) {
            if (($v = trim((string) ($a[$k] ?? ''))) !== '') {
                $params[$k] = $v;
            }
        }
        return [$params, null];
    }

    /**
     * Friendly words ("new sale", "statement", "low stock") or the raw
     * catalog key → a trigger key. Returns [key|null, error|null].
     */
    private function ntfTriggerFind(string $ref): array
    {
        if ($ref === '') {
            return [null, ['summary' => 'What kind of message — "new sale", "payment received", "statement", "purchase order", "low stock"?']];
        }
        $low = mb_strtolower($ref);
        $snake = str_replace(' ', '_', $low);
        if (array_key_exists($snake, ContextFactory::TRIGGERS)) {
            return [$snake, null];
        }
        // Every word must appear in the label — "sale payment" reaches
        // "Sale Payment Received" without demanding exact phrasing.
        $words = array_filter(preg_split('/\s+/', $low));
        $hits = collect(ContextFactory::TRIGGERS)->keys()->filter(function ($key) use ($words, $low) {
            $label = mb_strtolower(ContextFactory::TRIGGERS[$key]['label']);
            if (str_contains($label, $low) || str_contains($low, $label)) {
                return true;
            }
            foreach ($words as $w) {
                if (! str_contains($label, $w)) {
                    return false;
                }
            }
            return $words !== [];
        })->values();
        if ($hits->count() === 1) {
            return [$hits->first(), null];
        }
        if ($hits->count() > 1) {
            return [null, ['summary' => "'{$ref}' could mean a few messages — " . $hits->map(fn ($k) => "'" . ContextFactory::TRIGGERS[$k]['label'] . "'")->implode(', ') . '. Which one?']];
        }
        return [null, ['summary' => "No message kind matching '{$ref}' — the templates cover new sale, payment received, return, proforma/quotation sent, statement, purchase order, supplier payment, low stock, expiry, daily summary and security."]];
    }

    /**
     * Friendly document-type words → the catalog's document_type code.
     */
    private function ntfDocTypeFind(string $ref): array
    {
        $map = [
            'sale' => 'sale', 'invoice' => 'sale',
            'customer' => 'customer',
            'sale payment' => 'sale_payment', 'payment received' => 'sale_payment', 'payment' => 'sale_payment', 'receipt' => 'sale_payment',
            'return' => 'sales_return', 'sales return' => 'sales_return',
            'purchase order' => 'purchase_order', 'po' => 'purchase_order',
            'purchase payment' => 'purchase_payment', 'supplier payment' => 'purchase_payment',
            'proforma' => 'proforma',
            'quotation' => 'quotation', 'quote' => 'quotation',
        ];
        $low = mb_strtolower($ref);
        return isset($map[$low])
            ? [$map[$low], null]
            : [null, ['summary' => "'{$ref}' is not a document messages can be sent against — try sale, customer, payment, return, purchase order, purchase payment, proforma or quotation."]];
    }

    private function ntfDocLabel(string $type): string
    {
        return [
            'sale' => 'an invoice', 'customer' => 'a customer', 'sale_payment' => 'a sale payment',
            'sales_return' => 'a return', 'purchase_order' => 'a purchase order',
            'purchase_payment' => 'a supplier payment', 'proforma' => 'a proforma', 'quotation' => 'a quotation',
        ][$type] ?? 'a document';
    }

    private function ntfDocRef(string $type, $model): string
    {
        $field = [
            'sale' => 'invoice_no', 'customer' => 'code', 'sale_payment' => 'payment_no',
            'sales_return' => 'return_number', 'purchase_order' => 'po_number',
            'purchase_payment' => 'payment_no', 'proforma' => 'proforma_number', 'quotation' => 'quote_number',
        ][$type] ?? 'id';
        return (string) ($model->{$field} ?? $model->getKey());
    }

    /**
     * Resolve one company/branch-scoped document by its number or id.
     * Returns [model|null, error|null].
     */
    private function ntfDocFind(string $type, string $ref): array
    {
        if ($ref === '') {
            return [null, ['summary' => 'Which document? Give its number — an invoice number, PO number or a customer code.']];
        }
        $class = ContextFactory::DOCUMENT_MODELS[$type];
        $model = ctype_digit($ref) ? $class::find((int) $ref) : null;

        if (! $model) {
            $fields = [
                'sale' => ['invoice_no'], 'customer' => ['code', 'name'],
                'sale_payment' => ['payment_no', 'reference_no'], 'sales_return' => ['return_number'],
                'purchase_order' => ['po_number'], 'purchase_payment' => ['payment_no', 'reference_no'],
                'proforma' => ['proforma_number'], 'quotation' => ['quote_number'],
            ][$type];
            $candidates = $class::query()
                ->where(fn ($q) => collect($fields)->each(fn ($f) => $q->orWhere($f, 'like', "%{$ref}%")))
                ->limit(6)->get();
            if ($candidates->count() > 1) {
                $exact = $candidates->first(fn ($m) => collect($fields)->contains(fn ($f) => strcasecmp((string) ($m->{$f} ?? ''), $ref) === 0));
                $model = $exact;
                if (! $model) {
                    $names = $candidates->map(fn ($m) => "'" . $this->ntfDocRef($type, $m) . "'")->implode(', ');
                    return [null, ['summary' => "Several documents match '{$ref}' — {$names}. Which one?"]];
                }
            } else {
                $model = $candidates->first();
            }
        }
        $bare = [
            'sale' => 'invoice', 'customer' => 'customer', 'sale_payment' => 'sale payment',
            'sales_return' => 'return', 'purchase_order' => 'purchase order',
            'purchase_payment' => 'supplier payment', 'proforma' => 'proforma', 'quotation' => 'quotation',
        ][$type] ?? 'document';
        return $model
            ? [$model, null]
            : [null, ['summary' => "No {$bare} matching '{$ref}' in your scope — check the number."]];
    }
}
