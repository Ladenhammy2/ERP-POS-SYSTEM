<?php

namespace App\Services\HRMbot;

use App\Models\Company;
use Illuminate\Support\Carbon;

/**
 * Single source of delivery policy — same pattern as CalendarPolicy and
 * WeeklyPlanPolicy. Companies override keys in `delivery_settings`.
 * Both the backend controllers and get_delivery_policy read this — the
 * assistant and the pages always agree.
 */
class DeliveryPolicy
{
    public const DEFAULTS = [
        // Proof of delivery — markDelivered requires a stored signature
        // OR the recipient's name recorded by the fulfiller.
        'pod_rule'            => 'signature_or_recipient', // signature_or_recipient | signature_required
        // Dispatch must first record a phone confirmation with the
        // recipient when true (contact_confirmed_at/by).
        'require_phone_confirmation' => false,
        // Areas dispatch flagged blocked — each entry is a plain string
        // or {area, reason, from, to}; from/to make a block seasonal
        // (rainy-season closures) without editing individual deliveries.
        'blocked_areas'       => [],
        // Hard refusal — deliveries into these areas are rejected at
        // create, not merely warned (security no-go zones).
        'no_go_areas'         => [],
        // Safety protocol contacts — surfaced verbatim by the tools.
        'emergency_contact'   => null,   // e.g. {name, phone}
        'escalation_contact'  => null,   // incidents escalate here
        // Service levels and cut-offs — informational today (no fee or
        // ETA engine exists) but stored here so page and tool agree.
        'service_levels'      => ['standard'],
        'same_day_cutoff'     => null,   // e.g. '12:00'
        'cancellation_fee_pct' => 0,     // shown in cancel preview
        'max_delivery_attempts' => 'no_attempts_flow', // honest: no attempts exist
        // Cross-border — document requirements are advisory text only;
        // a legal adviser must confirm them, the app does not enforce.
        'cross_border_enabled'  => false,
        'cross_border_documents' => [],
        'notification_channels' => ['database', 'email'],
        'notification_language'   => 'en', // en only today — no SMS channel
        // No GPS/tracking exists — retention policy applies to the
        // tracking timeline rows, not coordinates.
        'tracking_retention_days' => 365,
        // Honest capability flags — none of these exist in this module.
        'estimated_windows'   => 'none',       // no ETA engine
        'cod_ledger'          => 'none',       // no cash-on-delivery concept
        'mobile_money'        => 'not_integrated',
        'offline_capture'     => 'not_supported',
        'driver_tracking'     => 'none',
        'bulk_operations'     => 'none',
        'assignments'         => 'none',       // no driver/vehicle assignment
        'fleet'               => 'none',       // no vehicles/fuel/maintenance
        'customer_portal'     => 'none',       // no customer accounts/OTP
        'returns_flow'        => 'none',       // no warehouse receipt events
        'payroll_trip_link'   => 'none',       // no trips to pay against
        'create_rate_limit'   => 20,           // per actor per day (tool layer)
    ];

    public static function for(?Company $company): array
    {
        $overrides = (array) ($company?->delivery_settings ?? []);
        return array_merge(self::DEFAULTS, array_filter($overrides, fn ($v) => $v !== null));
    }

    /**
     * Does a location string touch a flagged-blocked area TODAY?
     * Returns ['area' => …, 'reason' => ?string] or null.
     */
    public static function blockedArea(array $policy, ?string $location): ?array
    {
        return self::matchArea((array) ($policy['blocked_areas'] ?? []), $location);
    }

    /** No-go areas hard-refuse at create — same entry shape. */
    public static function noGoArea(array $policy, ?string $location): ?array
    {
        return self::matchArea((array) ($policy['no_go_areas'] ?? []), $location);
    }

    private static function matchArea(array $entries, ?string $location): ?array
    {
        $loc = mb_strtolower((string) $location);
        foreach ($entries as $entry) {
            $area   = is_array($entry) ? (string) ($entry['area'] ?? '') : (string) $entry;
            $reason = is_array($entry) ? ($entry['reason'] ?? null) : null;
            $from   = is_array($entry) ? ($entry['from'] ?? null) : null;
            $to     = is_array($entry) ? ($entry['to'] ?? null) : null;
            if ($area === '' || ! str_contains($loc, mb_strtolower($area))) {
                continue;
            }
            // Seasonal window — outside it the block does not apply.
            $today = Carbon::today();
            if ($from && $today->lt(Carbon::parse($from))) {
                continue;
            }
            if ($to && $today->gt(Carbon::parse($to))) {
                continue;
            }
            return ['area' => $area, 'reason' => $reason];
        }
        return null;
    }
}
