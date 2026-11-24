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
use Modules\Notifications\Support\SafeGatewayUrl;
use Modules\Notifications\Support\SecretMasker;

class SettingController extends Controller
{
    /** Structural keys each gateway config may carry — nothing else lands. */
    private const ALLOWED_CONFIG_KEYS = [
        'smtp_config' => ['host', 'port', 'encryption', 'username', 'password', 'timeout', 'max:50'],
        'sms_config' => ['url', 'method', 'to_param', 'message_param', 'sender_id', 'sender_param', 'headers', 'extra_params', 'success_field', 'success_value', 'max:50'],
        'whatsapp_config' => ['url', 'token', 'instance_id', 'instance_param', 'phone_param', 'body_param', 'extra_params', 'max:50'],
    ];

    public function show(Request $request): JsonResponse
    {
        $settings = NtfSetting::forCompany(BranchScope::companyId());

        // NTF-11 — the staff directory is picker material for editors,
        // not read-tier data: only notifications.manage holders (and
        // admins) get the user list; the viewer tier sees an empty one.
        $canManage = $request->user()->isAdmin()
            || $request->user()->hasPermission('notifications.manage');

        $users = $canManage
            ? User::withoutGlobalScopes()
                ->where(function ($q) {
                    $q->whereHas('companies', fn ($c) => $c->where('companies.id', BranchScope::companyId()))
                        ->orWhereHas('branches', fn ($b) => $b->where('branches.company_id', BranchScope::companyId()));
                })
                ->select('id', 'name', 'email')
                ->orderBy('name')
                ->get()
            : collect();

        return response()->json([
            'data' => $settings->masked(),
            'internal_users' => $users,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        // Gateway config, schedules and recipient lists are company-wide —
        // a branch-restricted holder must not redirect every message.
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'email_mode' => 'nullable|in:system,custom',
            'email_from_name' => 'nullable|string|max:120',
            'email_from_address' => 'nullable|email|max:255',
            'smtp_config' => 'nullable|array|max:50',
            'smtp_config.host' => 'nullable|string|max:255',
            'smtp_config.port' => 'nullable|integer|min:1|max:65535',
            'smtp_config.encryption' => 'nullable|in:ssl,tls,none',
            'smtp_config.username' => 'nullable|string|max:255',
            'smtp_config.password' => 'nullable|string|max:255',
            'sms_config' => 'nullable|array|max:50',
            'sms_config.url' => 'nullable|string|max:500',
            'sms_config.method' => 'nullable|in:get,post',
            'whatsapp_config' => 'nullable|array|max:50',
            'whatsapp_config.url' => 'nullable|string|max:500',
            'internal_recipient_ids' => 'nullable|array|max:100',
            'internal_recipient_ids.*' => ['integer', \App\Support\TenantRule::companyUser()],
            'low_stock_schedule' => 'nullable|in:hourly,daily,weekly,off',
            'daily_summary_time' => 'nullable|date_format:H:i',
            'expiry_alert_schedule' => 'nullable|in:hourly,daily,weekly,off',
            'expiry_alert_days' => 'nullable|integer|min:1|max:365',
        ]);

        $settings = NtfSetting::forCompany(BranchScope::companyId());

        // NTF-06 — whatever lands on the PLATFORM mailer must carry the
        // platform domain in From, or a tenant can phish with the app's
        // own sender reputation. Effective mailer = custom SMTP only when
        // the mode AND a host are set — a custom-mode row with no host
        // silently falls back to the platform mailer too.
        $effectiveMode = $validated['email_mode'] ?? $settings->email_mode;
        $effectiveHost = array_key_exists('smtp_config', $validated)
            ? ($validated['smtp_config']['host'] ?? null)
            : ($settings->smtp_config['host'] ?? null);
        $effectiveFrom = array_key_exists('email_from_address', $validated)
            ? $validated['email_from_address']
            : $settings->email_from_address;

        if (! ($effectiveMode === 'custom' && $effectiveHost) && $effectiveFrom) {
            $platformDomain = strtolower((string) substr((string) strrchr((string) config('mail.from.address'), '@'), 1));
            $fromDomain = strtolower((string) substr((string) strrchr($effectiveFrom, '@'), 1));
            abort_unless($platformDomain !== '' && $fromDomain === $platformDomain, 422,
                "System-mail sender must use the platform domain ({$platformDomain}) — configure a custom SMTP host or clear the sender address.");
        }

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

        return response()->json(['message' => __('Notification settings saved.')]);
    }

    /**
     * Send a test email through the configured channel — to the acting
     * user only (arbitrary-address testing is a spam/spoofing vector).
     */
    public function testEmail(Request $request): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();
        $validated = $request->validate(['email' => 'required|email|max:255']);

        $user = $request->user();

        // NTF-05 — only a superadmin may test against a foreign address.
        // For tenant users the configured gateway + from-identity makes
        // arbitrary-address testing a bounded phishing relay, even at
        // 10/hour.
        if (! $user->is_superadmin && $validated['email'] !== $user->email) {
            abort(403, __('Test emails can only go to your own address.'));
        }

        $key = 'ntf:test:user:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return response()->json(['message' => __('Too many test emails — try again later.')], 429);
        }
        RateLimiter::hit($key, 3600);

        $settings = NtfSetting::forCompany(BranchScope::companyId());

        $log = new NtfLog([
            'company_id' => BranchScope::companyId(),
            'channel' => 'email',
            'template_for' => '_test',
            'recipient_address' => $validated['email'],
            'subject' => __('Test email — Notification Center'),
            'message_body' => '<p>'.__('This is a test email from the Notification Center module. If you received it, your mail configuration is working.').'</p>',
            'status' => 'queued',
            'created_by' => $user->id,
        ]);
        $log->save();

        app(\Modules\Notifications\Services\DispatchService::class)->deliver($log);

        NtfAudit::log('test_email_sent', 'NtfLog', $log->id, '_test',
            "Test email sent to {$validated['email']}", null,
            ['status' => $log->status, 'error' => $log->error_message]);

        return $log->status === 'sent'
            ? response()->json(['message' => __('Test email sent successfully.')])
            : response()->json(['message' => __('Test email failed: :error', ['error' => $log->error_message])], 422);
    }

    // ─── Internals ───────────────────────────────────────────────────

    /**
     * Gateway URLs/hosts are server-side request targets — resolve-and-
     * check them (SafeGatewayUrl) so DNS tricks, IP-literal encodings and
     * metadata endpoints can't slide past a string-only inspection. The
     * channels re-check at send time; this is the early-error layer.
     */
    private function assertSafeConfig(string $cfgKey, array $cfg): void
    {
        if (! empty($cfg['url'])) {
            SafeGatewayUrl::assertSafe($cfg['url'], "{$cfgKey}.url");
        }

        if ($cfgKey === 'smtp_config' && ! empty($cfg['host'])) {
            // SMTP has no URL to validate — the host itself is the SSRF
            // target (Symfony Mailer connects to it at send time).
            SafeGatewayUrl::assertSafeHost((string) $cfg['host'], 'smtp_config.host');

            if (($cfg['encryption'] ?? null) === 'none') {
                // Plaintext credentials can only flow to a PROVEN private
                // relay — an unresolvable host can't prove anything.
                $ips = SafeGatewayUrl::resolve((string) $cfg['host']);
                abort_unless($ips !== []
                    && count(array_filter($ips, fn ($ip) => ! SafeGatewayUrl::isPrivate($ip))) === 0,
                    422, 'Unencrypted SMTP is only allowed for local/private relays.');
            }
        }
    }

    /** Recursively restore bullet-masked secrets from the stored config. */
    private function restoreMasked(array $new, array $stored): array
    {
        foreach ($new as $k => $v) {
            if (is_array($v) && isset($stored[$k]) && is_array($stored[$k])) {
                $new[$k] = $this->restoreMasked($v, $stored[$k]);
            } elseif ($v === SecretMasker::MASK) {
                // NTF-10 — exact sentinel match: a credential literally
                // set to bullets stores as itself instead of silently
                // restoring the previous secret.
                $new[$k] = $stored[$k] ?? null;
            }
        }

        return $new;
    }
}
