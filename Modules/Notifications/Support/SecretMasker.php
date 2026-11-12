<?php

namespace Modules\Notifications\Support;

/**
 * NTF-02 — credential masking for API responses and audit diffs.
 *
 * The old key-name regex only caught key|token|secret|password|auth|
 * credential — a gateway credential stored as extra_params.sig / .hmac /
 * .pass sailed through in clear to every notifications.center viewer
 * AND into audit_logs.new_values. Two changes:
 *
 *   1. The key-name list now covers the common credential aliases.
 *   2. `headers` and `extra_params` are opaque credential maps by
 *      design — EVERY leaf inside them is masked regardless of its key.
 *
 * One implementation, three call sites: NtfSetting::masked() (API echo),
 * NtfAudit::maskSecrets() (audit diffs) — the audit copy writes '***'.
 */
class SecretMasker
{
    public const MASK = '••••••••';
    public const AUDIT_MASK = '***';

    private const SENSITIVE_KEY =
        '/key|token|secret|password|passwd|auth|credential|signature|sig|hmac|private|cert|salt|bearer|jwt|pin|seed|pass/i';

    /** Subtree names whose entire contents are treated as secret. */
    private const OPAQUE_MAPS = ['headers', 'extra_params'];

    /**
     * @param mixed $value      config/settings fragment to mask
     * @param string $replacement  what to write in place of secrets
     */
    public static function mask(mixed $value, string $replacement = self::MASK): mixed
    {
        return self::walk($value, false, $replacement);
    }

    private static function walk(mixed $value, bool $insideOpaque, string $replacement): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = self::walk(
                    $v,
                    $insideOpaque || in_array((string) $k, self::OPAQUE_MAPS, true),
                    $replacement
                );
            } elseif ($insideOpaque
                || ($v !== null && $v !== '' && preg_match(self::SENSITIVE_KEY, (string) $k))) {
                $value[$k] = $replacement;
            }
        }

        return $value;
    }
}
