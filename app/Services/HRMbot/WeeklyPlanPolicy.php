<?php

namespace App\Services\HRMbot;

use App\Models\Company;

/**
 * Single source of weekly-plan policy — same pattern as CalendarPolicy.
 * Companies override individual keys in `weekly_plan_settings`; an empty
 * row still yields a complete, honest policy. `get_weekly_plan_policy`,
 * the controllers and the sweep all read here — nothing lives only in
 * prompts.
 */
class WeeklyPlanPolicy
{
    public const DEFAULTS = [
        // ── Use of plans ──────────────────────────────────────────
        // Whether plans feed appraisals, bonuses or discipline. Staff
        // must be told; managers must never judge plan *wording*.
        'appraisal_use'       => 'evidence_only',  // evidence_only | formal_input | not_used
        'bonus_use'           => 'not_used',
        'discipline_use'      => 'not_used',
        'monitoring_use'      => 'prohibited',     // never a surveillance feed

        // ── Review & workload ─────────────────────────────────────
        'acknowledge_allowed' => true,             // lightweight approve
        'auto_approval'       => 'off',            // off — every plan gets a human decision
        'review_sla_days'     => 3,                // sweep flags items older than this
        // Submission deadline — ISO weekday (1=Mon..7=Sun) inside the plan
        // week + local time; submit after it marks is_late (computed by
        // the server, never supplied by the caller).
        'submit_deadline'     => ['weekday' => 1, 'time' => '09:00'],
        'carry_over'          => 'allowed',        // allowed | disallowed
        'capacity_rule'       => 'workdays_minus_leave_holidays_rest',

        // ── Amendments & fairness ─────────────────────────────────
        // Field roles change mid-week; edits are normal and visible via
        // the change log — never treated as suspicious.
        'amendment_rule'      => 'normal_and_visible',

        // ── People & language ─────────────────────────────────────
        'language'            => 'any',            // user's wording preserved verbatim, never translated unless asked
        'field_staff_route'   => 'staff_assigned', // no-desk staff: a manager assigns the plan (created_by recorded)
        'leaver_handover'     => 'flag_reviewers', // sweep flags open plans of inactive employees

        // ── Reach ─────────────────────────────────────────────────
        'reminder_channels'   => ['database', 'email'], // no SMS/WhatsApp sender exists
        'offline_drafts'      => 'not_supported',       // POS offline stack is terminal-scoped
        'reply_style'         => 'brief',               // low-cost phones

        // ── Links to other modules (honest capabilities) ──────────
        'goals'               => 'none',           // no Goals module exists — no goal linking
        'projects'            => 'customers',      // day entries link customers, not project codes
        'templates'           => 'none',           // no task-template feature exists
        'deadlines'           => 'policy_set',     // see submit_deadline — late submits flagged is_late

        // ── Reports ───────────────────────────────────────────────
        'reports_describe'    => 'process',        // rates describe the work process, never rank people
    ];

    /** Merged policy for a company — empty settings still complete. */
    public static function for(?Company $company): array
    {
        $overrides = (array) ($company?->weekly_plan_settings ?? []);
        return array_merge(self::DEFAULTS, array_filter($overrides, fn ($v) => $v !== null));
    }

    /**
     * The submission deadline for a plan week — `weekday` inside the week
     * (1=Monday..7=Sunday) at `time` in the company timezone. Returns a
     * timezone-aware datetime, or null when no deadline is configured.
     */
    public static function deadlineFor(\Carbon\Carbon $weekStart, array $policy): ?\Carbon\Carbon
    {
        $spec = $policy['submit_deadline'] ?? null;
        if (! is_array($spec)) {
            return null;
        }
        $weekday = (int) ($spec['weekday'] ?? 0);
        if ($weekday < 1 || $weekday > 7) {
            return null;
        }
        $day = $weekStart->copy()->startOfWeek(\Carbon\Carbon::MONDAY)->addDays($weekday - 1);
        [$h, $m] = array_map('intval', explode(':', (string) ($spec['time'] ?? '00:00')) + [0, 0]);
        return $day->setTime($h, $m);
    }
}
