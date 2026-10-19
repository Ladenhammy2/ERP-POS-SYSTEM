<?php

namespace App\Support;

use App\Models\HRMbot\AuditLog;

/**
 * Turns high-risk audit events into live security alerts through the
 * Notifications module's 'security_alert' trigger.
 *
 * Registered from AppServiceProvider on AuditLog::created — every audited
 * system already writes the row, so the alert layer needs zero changes
 * in the auditing call sites. When the Notifications module is absent
 * the bridge no-ops and nothing breaks.
 */
class SecurityAlertMap
{
    /**
     * audit module + action → human-readable alert label.
     * Only genuinely security-relevant events map — noise breeds the
     * alert fatigue this feature is meant to prevent.
     */
    private const MAP = [
        'auth' => [
            'login_failed' => 'Repeated failed login attempts',
            'login_denied' => 'Login denied (permissionless account)',
            // Written by the SystemMonitor module's device-trust listener;
            // dead entries when the module is absent.
            'login_new_device' => 'Sign-in from a new device',
            'login_new_ip' => 'Sign-in from a new IP address',
        ],
        'user' => [
            'created' => 'User account created',
            'updated' => 'User account changed',
            'deleted' => 'User account deleted',
        ],
        'role' => [
            'created' => 'Role created',
            'updated' => 'Role permissions changed',
            'deleted' => 'Role deleted',
        ],
        'permission' => [
            'created' => 'Permission created',
            'updated' => 'Permission changed',
            'deleted' => 'Permission deleted',
        ],
        'superadmin' => [
            'impersonation_started' => 'User impersonation started',
        ],
        'Accounting' => [
            'posting_failed' => 'Accounting posting failed',
        ],
        'accounting_journal' => [
            'voided' => 'Journal voided',
        ],
        'acc_period' => [
            'reopened' => 'Accounting period reopened',
        ],
        'account_mapping' => [
            'updated' => 'Account mappings changed',
        ],
        'accounting_verify' => [
            'balance_corrected' => 'Ledger balance corrected',
        ],
        'bank_reconciliation' => [
            'statement_confirmed' => 'Statement confirmed',
            'statement_deleted' => 'Reconciliation statement deleted',
        ],
        'data_export' => [
            'exported' => 'Data export performed',
        ],
        'notifications' => [
            'template_updated' => 'Notification template changed',
            'template_created' => 'Notification template created',
            'settings_updated' => 'Notification gateway settings changed',
            'security_delivery_failed' => 'Security notification failed to deliver',
        ],
        'backup' => [
            'failed' => 'Backup failed',
            'deleted' => 'Backup deleted',
        ],
        // Written by the SystemMonitor module's IP blocklist; dead
        // entries when the module is absent.
        'system_monitor' => [
            'ip_blocked' => 'IP address blocked',
            'ip_unbanned' => 'IP block removed',
        ],
    ];

    /**
     * Failed logins alert only on a burst — a single typo'd password is
     * not an attack; five in ten minutes almost always is.
     */
    private const LOGIN_BURST_ALERT_AT = [5, 15, 30];

    /**
     * A failed security-alert delivery re-raises the alert over surviving
     * channels — but if every enabled channel is broken, each new failure
     * would spawn the next alert forever. The audit row is always written
     * (the forensic record); only the re-dispatch is deduplicated — one
     * escalation per company per trigger per hour.
     */
    private const DELIVERY_FAILURE_ALERT_COOLDOWN_MINUTES = 60;

    public static function dispatch(AuditLog $log): void
    {
        $label = self::MAP[$log->module][$log->action] ?? null;

        if (! $label || ! $log->company_id) {
            return;
        }

        if ($log->module === 'auth' && $log->action === 'login_failed' && ! self::isLoginBurst($log)) {
            return;
        }

        if ($log->module === 'notifications' && $log->action === 'security_delivery_failed'
            && self::recentDeliveryFailureAlertExists($log)) {
            return;
        }

        try {
            app(NotificationDispatcher::class)->triggerSystem('security_alert', (int) $log->company_id, [
                'event' => $label,
                'actor' => $log->user?->name ?? 'system',
                'subject_name' => $log->subject_name ?? trim(($log->subject_type ?? '').' #'.($log->subject_id ?? '')),
                'detail' => $log->description ?? '',
                'ip_address' => $log->ip_address ?? '',
                'occurred_at' => $log->created_at?->toDateTimeString() ?? now()->toDateTimeString(),
                'audit_module' => $log->module,
                'audit_action' => $log->action,
            ]);
        } catch (\Throwable $ignored) {
            // Alerting must never break the operation that produced the
            // audit row — a notification outage can't block business.
        }
    }

    /**
     * Alert exactly at the burst thresholds (5, 15, 30 fails / 10 min)
     * instead of per-attempt — bounded alerts, still loud.
     */
    private static function isLoginBurst(AuditLog $log): bool
    {
        $count = AuditLog::withoutGlobalScopes()
            ->where('company_id', $log->company_id)
            ->where('module', 'auth')
            ->where('action', 'login_failed')
            ->where('subject_id', $log->subject_id)
            ->where('created_at', '>=', now()->subMinutes(10))
            ->count();

        return in_array($count, self::LOGIN_BURST_ALERT_AT, true);
    }

    /**
     * True when an earlier security_delivery_failed audit for the same
     * company + trigger exists inside the cooldown window — the escalation
     * already fired, so this failure is recorded but not re-alerted.
     */
    private static function recentDeliveryFailureAlertExists(AuditLog $log): bool
    {
        return AuditLog::withoutGlobalScopes()
            ->where('company_id', $log->company_id)
            ->where('module', 'notifications')
            ->where('action', 'security_delivery_failed')
            ->where('subject_name', $log->subject_name)
            ->where('id', '!=', $log->id)
            ->where('created_at', '>=', now()->subMinutes(self::DELIVERY_FAILURE_ALERT_COOLDOWN_MINUTES))
            ->exists();
    }
}
