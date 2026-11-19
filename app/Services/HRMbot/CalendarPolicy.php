<?php

namespace App\Services\HRMbot;

use App\Models\Company;
use Illuminate\Support\Facades\Session;

/**
 * Per-company calendar policy — the single settings row the backend and
 * the assistant's get_calendar_policy both read. Anything not stored
 * falls back to these defaults, so an empty row is a complete policy.
 */
class CalendarPolicy
{
    public const DEFAULTS = [
        'working_days' => [1, 2, 3, 4, 5],          // ISO weekday: 1=Mon … 7=Sun (shift assignments override per employee)
        'work_start' => '08:00',
        'work_end' => '17:00',
        'no_meeting_weekdays' => [],                 // e.g. [5] = no meetings on Fridays (warning, not a block)
        'max_attendees_per_event' => 20,
        'max_invitations_per_day' => 60,
        // Live: 'private' makes meetings default to is_private=true
        // (participants only); anything else = visible to meetings.view.
        'default_visibility' => 'attendees_only',
        'reminder_minutes' => [1440, 60, 30],        // 1 day, 1h, 30m — fixed system sends, not per-event
        'reminder_channels' => ['database', 'email'],// no SMS/push sender exists in this deployment
        // Recorded decisions — the backend and get_calendar_policy both
        // read these so the same answer reaches page, AI and audits.
        'display_timezone' => 'company',             // events display in company time; no per-user zones exist
        'language' => 'en',
        'calendar_system' => 'gregorian',            // no Hijri calendar layer
        'holiday_owner' => 'attendance.holiday.manage',
        'late_holiday_rule' => 'flag_owners',        // meetings+leave owners notified; nothing moved or refunded silently
        'monitoring_use' => 'prohibited',            // calendar data is never used to monitor or compare employees
        'integrations' => 'none',                    // no Google/Outlook/Zoom/Teams sync
        'leaver_handling' => 'records_persist',      // leaver meetings stay on record; HR decides outcomes
    ];

    public static function for(?int $companyId = null): array
    {
        $companyId = $companyId ?? Session::get('current_company_id');
        $stored = $companyId
            ? (Company::withoutGlobalScopes()->find($companyId)?->calendar_settings ?? [])
            : [];

        return array_merge(self::DEFAULTS, is_array($stored) ? $stored : []);
    }
}
