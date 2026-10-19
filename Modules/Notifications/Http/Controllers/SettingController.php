<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Support\NtfAudit;

class SettingController extends Controller
{
    /** Structural keys each gateway config may carry — nothing else lands. */
    private const ALLOWED_CONFIG_KEYS = [
        'smtp_config' => ['host', 'port', 'encryption', 'username', 'password', 'timeout'],
        'sms_config' => ['url', 'method', 'to_param', 'message_param', 'sender_id', 'sender_param', 'headers', 'extra_params', 'success_field', 'success_value'],
        'whatsapp_config' => ['url', 'token', 'instance_id', 'instance_param', 'phone_param', 'body_param', 'extra_params'],
    ];

    public function show(): JsonResponse
    {
        $settings = NtfSetting::forCompany(BranchScope::companyId());

        // Candidate internal recipients — company users for the picker.
        $users = User::withoutGlobalScopes()
            ->where(function ($q) {
                $q->whereHas('companies', fn ($c) => $c->where('companies.id', BranchScope::companyId()))
                    ->orWhereHas('branches', fn ($b) => $b->where('branches.company_id', BranchScope::companyId()));
            })
            ->select('id', 'name', 'email')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $settings->masked(),
            'internal_users' => $users,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email_mode' => 'nullable|in:system,custom',
            'email_from_name' => 'nullable|string|max:120',
            'email_from_address' => 'nullable|email|max:255',
            'smtp_config' => 'nullable|array',
            'smtp_config.host' => 'nullable|string|max:255',
            'smtp_config.port' => 'nullable|integer|min:1|max:65535',
            'smtp_config.encryption' => 'nullable|in:ssl,tls,none',
            'smtp_config.username' => 'nullable|string|max:255',
            'smtp_config.password' => 'nullable|string|max:255',
            'sms_config' => 'nullable|array',
            'sms_config.url' => 'nullable|string|max:500',
            'sms_config.method' => 'nullable|in:get,post',
            'whatsapp_config' => 'nullable|array',
            'whatsapp_config.url' => 'nullable|string|max:500',
            'internal_recipient_ids' => 'nullable|array|max:100',
            'internal_recipient_ids.*' => ['integer', \App\Support\TenantRule::companyUser()],
            'low_stock_schedule' => 'nullable|in:hourly,daily,weekly,off',
            'daily_summary_time' => 'nullable|date_format:H:i',
            'expiry_alert_schedule' => 'nullable|in:hourly,daily,weekly,off',
            'expiry_alert_days' => 'nullable|integer|min:1|max:365',
        ]);

        $settings = NtfSetting::forCompany(BranchScope::companyId());
        $old = NtfAudit::maskSecrets(Arr::only($settings->toArray(), array_keys($validated)));

        foreach (['smtp_config', 'sms_config', 'whatsapp_config'] as $cfgKey) {
            // Read the raw input, not $validated — Laravel strips nested
            // keys that have no explicit rule (headers, extra_params).
            $cfg = $request->input($cfgKey);
            if (! is_array($cfg)) {
                continue;
            }

            // Only whitelisted structural keys are stored — extra params and
            // headers remain free-form maps, everything else is dropped.
            $cfg = array_intersect_key($cfg, array_flip(self::ALLOWED_CONFIG_KEYS[$cfgKey]));

            $this->assertSafeConfig($cfgKey, $cfg);

            // Masked secrets echoed back unchanged must not overwrite the
            // stored value — restore them recursively (headers.Authorization
            // is a nested secret).
            $validated[$cfgKey] = $this->restoreMasked($cfg, $settings->{$cfgKey} ?? []);
        }

        $settings->update($validated);

        // Gateway edits redirect every future message — always on record.
        NtfAudit::log(
            'settings_updated',
            'NtfSetting',
            $settings->id,
            'notification_settings',
            'Notification settings updated'
                . (isset($validated['sms_config']) || isset($validated['whatsapp_config']) || isset($validated['smtp_config'])
                    ? ' — gateway configuration changed' : ''),
            $old,
            NtfAudit::maskSecrets($validated)
        );

        return response()->json(['message' => 'Notification settings saved.']);
    }

    /**
     * Send a test email through the configured channel — to the acting
     * user only (arbitrary-address testing is a spam/spoofing vector).
     */
    public function testEmail(Request $request): JsonResponse
    {
        $validated = $request->validate(['email' => 'required|email']);

        $user = $request->user();

        // admins may target any address; everyone else gets it at their own —
        // arbitrary-address testing is a spam/spoofing vector. (notifications
        // .manage expands to notifications.*, so a permission check here
        // would be dead code.)
        if (! $user->isAdmin() && $validated['email'] !== $user->email) {
            abort(403, 'Test emails can only go to your own address.');
        }

        $key = 'ntf:test:user:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return response()->json(['message' => 'Too many test emails — try again later.'], 429);
        }
        RateLimiter::hit($key, 3600);

        $settings = NtfSetting::forCompany(BranchScope::companyId());

        $log = new NtfLog([
            'company_id' => BranchScope::companyId(),
            'channel' => 'email',
            'template_for' => '_test',
            'recipient_address' => $validated['email'],
            'subject' => 'Test email — Notification Center',
            'message_body' => '<p>This is a test email from the Notification Center module. '
                .'If you received it, your mail configuration is working.</p>',
            'status' => 'queued',
            'created_by' => $user->id,
        ]);
        $log->save();

        app(\Modules\Notifications\Services\DispatchService::class)->deliver($log);

        NtfAudit::log('test_email_sent', 'NtfLog', $log->id, '_test',
            "Test email sent to {$validated['email']}", null,
            ['status' => $log->status, 'error' => $log->error_message]);

        return $log->status === 'sent'
            ? response()->json(['message' => 'Test email sent successfully.'])
            : response()->json(['message' => 'Test email failed: '.$log->error_message], 422);
    }

    // ─── Internals ───────────────────────────────────────────────────

    /**
     * Gateway URLs are server-side request targets — enforce a sane
     * scheme and keep them off link-local/metadata hosts.
     */
    private function assertSafeConfig(string $cfgKey, array $cfg): void
    {
        if (! empty($cfg['url'])) {
            $this->assertSafeUrl($cfg['url'], "{$cfgKey}.url");
        }

        if ($cfgKey === 'smtp_config' && ($cfg['encryption'] ?? null) === 'none') {
            $host = (string) ($cfg['host'] ?? '');
            abort_unless($host === '' || $this->isPrivateHost($host), 422,
                'Unencrypted SMTP is only allowed for local/private relays.');
        }
    }

    private function assertSafeUrl(string $url, string $field): void
    {
        $host = parse_url($url, PHP_URL_HOST);
        abort_unless($host !== false && $host !== null, 422, "{$field} is not a valid URL.");

        // Link-local/cloud-metadata is never a legitimate gateway target.
        abort_if(in_array(strtolower($host), ['169.254.169.254', 'metadata.google.internal'], true), 422,
            "{$field} points at a forbidden host.");

        // http is only acceptable to a private/LAN gateway — anything
        // public must be TLS so message contents + tokens stay encrypted.
        if (! str_starts_with(strtolower($url), 'https://')) {
            abort_unless($this->isPrivateHost($host), 422,
                "{$field} must use https:// for non-private hosts.");
        }
    }

    private function isPrivateHost(string $host): bool
    {
        if (in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP);

        return $ip !== false && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** Recursively restore bullet-masked secrets from the stored config. */
    private function restoreMasked(array $new, array $stored): array
    {
        foreach ($new as $k => $v) {
            if (is_array($v) && isset($stored[$k]) && is_array($stored[$k])) {
                $new[$k] = $this->restoreMasked($v, $stored[$k]);
            } elseif (is_string($v) && preg_match('/^\x{2022}+$/u', $v)) {
                $new[$k] = $stored[$k] ?? null;
            }
        }

        return $new;
    }
}
