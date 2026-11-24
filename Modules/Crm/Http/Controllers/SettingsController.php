<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Crm\Models\CrmSetting;

class SettingsController extends Controller
{
    private const GATEWAY_KEYS = ['email_gateway_config', 'sms_gateway_config'];

    private const SECRET_KEYS = ['password', 'api_key', 'api_secret', 'token'];

    private const SECRET_BAGS = ['headers', 'extra_params'];

    private const SECRET_NAME_PATTERN = '/auth|key|secret|token|passw|credential/i';

    private const BLOCKED_IPS = ['169.254.169.254', '169.254.170.2', '100.100.2.136'];

    public function show(): JsonResponse
    {
        $settings = CrmSetting::forCompany((int) session('current_company_id'));

        // Never leak secrets — gateway configs are write-mostly; surface
        // only non-sensitive keys.
        $data = $settings->toArray();
        foreach (self::GATEWAY_KEYS as $key) {
            if (is_array($data[$key] ?? null)) {
                foreach (self::SECRET_KEYS as $secret) {
                    unset($data[$key][$secret]);
                }
                foreach (self::SECRET_BAGS as $bag) {
                    foreach (($data[$key][$bag] ?? []) as $name => $value) {
                        if (is_string($value) && $value !== '' && preg_match(self::SECRET_NAME_PATTERN, (string) $name)) {
                            $data[$key][$bag][$name] = '';
                        }
                    }
                }
            }
        }

        return response()->json(['data' => $data]);
    }

    public function update(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'default_lead_source_id' => ['nullable', Rule::exists('crm_sources', 'id')->where('company_id', $companyId)],
            'default_life_stage_id' => ['nullable', Rule::exists('crm_life_stages', 'id')->where('company_id', $companyId)],
            'auto_assign_leads' => ['nullable', 'boolean'],
            'assignment_mode' => ['nullable', Rule::in(['round_robin', 'least_loaded'])],
            // PII retention window — null means "never anonymize". A 30-day
            // floor stops someone pointing the eraser at live records.
            'contact_retention_days' => ['nullable', 'integer', 'min:30', 'max:36500'],
            'email_gateway_config' => ['nullable', 'array', 'max:50'],
            'email_gateway_config.url' => $this->gatewayUrlRules(),
            'email_gateway_config.endpoint' => $this->gatewayUrlRules(),
            'sms_gateway_config' => ['nullable', 'array', 'max:50'],
            'sms_gateway_config.url' => $this->gatewayUrlRules(),
            'sms_gateway_config.endpoint' => $this->gatewayUrlRules(),
        ]);

        // validated() drops sibling keys under a parent that also has a
        // child rule — merge the submitted config back so headers, secrets
        // and extra params aren't silently wiped on every save.
        foreach (self::GATEWAY_KEYS as $key) {
            $raw = $request->input($key);
            if (isset($validated[$key]) && is_array($raw)) {
                $validated[$key] = array_merge($raw, $validated[$key]);
            }
        }

        $settings = CrmSetting::forCompany($companyId);
        $oldValues = $this->redacted($settings->toArray());

        foreach (self::GATEWAY_KEYS as $key) {
            if (! isset($validated[$key]) || ! is_array($validated[$key])) {
                continue;
            }
            $existing = $settings->getAttribute($key) ?? [];
            foreach (self::SECRET_KEYS as $secret) {
                if (! array_key_exists($secret, $validated[$key]) || $validated[$key][$secret] === '' || $validated[$key][$secret] === null) {
                    // Omitted or blank secret = keep the stored value.
                    if (isset($existing[$secret])) {
                        $validated[$key][$secret] = $existing[$secret];
                    }
                } else {
                    // Secrets are encrypted at rest — a database backup or
                    // read-only DB compromise no longer yields credentials.
                    $validated[$key][$secret] = $this->isEncrypted($validated[$key][$secret])
                        ? $validated[$key][$secret]
                        : Crypt::encryptString($validated[$key][$secret]);
                }
            }

            // Credentials also hide inside headers/extra_params bags (e.g.
            // an Authorization header) — same encrypt-at-rest treatment.
            foreach (self::SECRET_BAGS as $bag) {
                if (! is_array($validated[$key][$bag] ?? null)) {
                    continue;
                }
                $existingBag = (array) ($existing[$bag] ?? []);
                foreach ($validated[$key][$bag] as $name => $value) {
                    if (! preg_match(self::SECRET_NAME_PATTERN, (string) $name)) {
                        continue;
                    }
                    // Blank or null (ConvertEmptyStringsToNull) = keep the
                    // stored value; fresh plaintext gets encrypted.
                    if ($value === '' || $value === null) {
                        if (isset($existingBag[$name])) {
                            $validated[$key][$bag][$name] = $existingBag[$name];
                        }
                    } elseif (is_string($value) && ! $this->isEncrypted($value)) {
                        $validated[$key][$bag][$name] = Crypt::encryptString($value);
                    }
                }
            }
        }

        DB::transaction(function () use ($settings, $validated, $oldValues) {
            $settings->update($validated);
            $this->logAudit($settings, $oldValues);
        });

        return response()->json(['message' => __('CRM settings saved.'), 'data' => $settings->fresh()]);
    }

    private function gatewayUrlRules(): array
    {
        return [
            'nullable', 'url', 'max:500',
            fn ($attr, $value, $fail) => ($err = $this->gatewayUrlProblem($value)) ? $fail($err) : null,
        ];
    }

    /**
     * Whether a stored value is already Crypt ciphertext — prevents
     * double-encrypting values echoed back through the settings UI.
     */
    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Gateway URLs are a server-side request destination — every campaign
     * send POSTs contact phone numbers there. Public hostnames must use
     * HTTPS; private/LAN hosts (e.g. an on-prem SMS appliance) may use
     * HTTP. Link-local and cloud-metadata addresses are always refused.
     */
    private function gatewayUrlProblem(string $url): ?string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = parse_url($url, PHP_URL_HOST);

        if (! in_array($scheme, ['http', 'https'], true) || ! $host) {
            return 'Gateway URL must be an http(s) URL.';
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $records = @dns_get_record($host, DNS_A + DNS_AAAA) ?: [];
            $ips = array_merge(
                array_column($records, 'ip'),
                array_column($records, 'ipv6')
            );
            // Unresolvable hostnames are allowed — LAN gateways often use
            // local names only reachable inside the network. DNS is only
            // consulted to enforce the HTTPS rule on public endpoints.
            if ($ips === []) {
                return null;
            }
        }

        $hasPublic = false;
        foreach ($ips as $ip) {
            if (in_array($ip, self::BLOCKED_IPS, true)) {
                return 'This address is not allowed as a gateway.';
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                $hasPublic = true;
            }
        }

        if ($hasPublic && $scheme !== 'https') {
            return 'Public gateway endpoints must use HTTPS.';
        }

        return null;
    }

    /**
     * Copy of the settings payload with gateway secrets replaced by a
     * marker — audit rows must prove a change happened without storing
     * the credential itself.
     */
    private function redacted(array $values): array
    {
        foreach (self::GATEWAY_KEYS as $key) {
            if (is_array($values[$key] ?? null)) {
                foreach (self::SECRET_KEYS as $secret) {
                    if (array_key_exists($secret, $values[$key])) {
                        $values[$key][$secret] = '[secret]';
                    }
                }
                foreach (self::SECRET_BAGS as $bag) {
                    foreach (($values[$key][$bag] ?? []) as $name => $value) {
                        if (preg_match(self::SECRET_NAME_PATTERN, (string) $name) && $value !== '' && $value !== null) {
                            $values[$key][$bag][$name] = '[secret]';
                        }
                    }
                }
            }
        }

        return $values;
    }

    private function logAudit(CrmSetting $settings, array $oldValues): void
    {
        AuditLog::create([
            'company_id' => $settings->company_id,
            'branch_id' => null, // company-level config — never a branch stamp
            'user_id' => Auth::id(),
            'module' => 'crm_settings',
            'action' => 'updated',
            'subject_type' => 'CrmSetting',
            'subject_id' => $settings->id,
            'subject_name' => 'CRM settings',
            'description' => 'CRM settings updated',
            'old_values' => $oldValues,
            'new_values' => $this->redacted($settings->fresh()->toArray()),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
