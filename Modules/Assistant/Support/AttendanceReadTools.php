<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Staff-side attendance — the Attendance page's daily log, live
 * dashboard, punch feed, corrections queue, exceptions queue and
 * timesheets, replayed through the same controller endpoints. Reads
 * plus the corrections review decision (approve/reject with SoD).
 *
 * Every backend code is translated to plain English before output:
 * statuses, exception types, punch sources, lock states and minute
 * totals never reach the user as raw values.
 */
trait AttendanceReadTools
{
    private const ATT_DAY_STATUS = [
        'PRESENT' => 'present', 'ABSENT' => 'absent', 'LATE' => 'late',
        'ON_LEAVE' => 'on leave', 'HOLIDAY' => 'holiday',
        'INCOMPLETE' => 'incomplete', 'MISSED_PUNCH' => 'missed a punch',
    ];

    private const ATT_APPROVAL = [
        'PENDING' => 'awaiting review', 'APPROVED' => 'approved', 'REJECTED' => 'rejected',
    ];

    private const ATT_EXCEPTION_TYPE = [
        'MISSING_PUNCH' => 'missed punch', 'MISSING_CLOCK_IN' => 'missing clock-in',
        'MISSING_CLOCK_OUT' => 'missing clock-out', 'DUPLICATE_PUNCH' => 'duplicate punch',
        'EARLY_LEAVE' => 'left early', 'LATE_ARRIVAL' => 'arrived late',
        'LONG_BREAK' => 'long break', 'OUTSIDE_SCHEDULE' => 'punched outside schedule',
    ];

    private const ATT_CORRECTION_TYPE = [
        'MISSING_PUNCH' => 'a missing punch', 'TIME_ADJUSTMENT' => 'a time adjustment',
        'STATUS_OVERRIDE' => 'a status change', 'MANUAL_ENTRY' => 'a manual entry',
    ];

    private const ATT_EVENT_TYPE = [
        'CLOCK_IN' => 'clock-in', 'BREAK_START' => 'break start',
        'BREAK_END' => 'break end', 'CLOCK_OUT' => 'clock-out',
    ];

    private const ATT_EVENT_SOURCE = [
        'WEB' => 'web clock', 'MOBILE_APP' => 'mobile app', 'KIOSK' => 'kiosk',
        'BIOMETRIC' => 'biometric device', 'RFID' => 'card reader', 'MANUAL' => 'manual entry',
    ];

    private const ATT_VERIFICATION = [
        'GPS' => 'location', 'PIN' => 'PIN', 'RFID' => 'card',
        'FINGERPRINT' => 'fingerprint', 'FACE' => 'face', 'MANUAL' => 'manual',
    ];

    private const ATT_TIMESHEET_LOCK = [
        'OPEN' => 'open', 'LOCKED' => 'locked for payroll', 'EXPORTED' => 'exported for payroll',
    ];

    private const ATTENDANCE_READ_TOOLS = [
        'attendance_today' => [
            'description' => 'Live attendance picture for today — how many are present, late, absent, on leave or incomplete, plus the latest punch feed. Requires attendance.view.',
            'parameters' => [],
            'permission' => ['attendance.view', 'attendance.manage'],
            'module' => 'HRM',
            'handler' => 't_attendance_today',
        ],
        'attendance_daily_log' => [
            'description' => 'The daily attendance log — each employee\'s verdict per working day (present, absent, late, on leave, holiday, incomplete or missed punch) with first-in, last-out, worked/late/overtime minutes and the manager review state. Filter by employee, date range, status or review state. Requires attendance.view.',
            'parameters' => [
                'employee' => ['type' => 'string', 'description' => 'Name or employee number'],
                'from' => ['type' => 'string', 'description' => 'Start date Y-m-d'],
                'to' => ['type' => 'string', 'description' => 'End date Y-m-d'],
                'status' => ['type' => 'string', 'description' => 'present | absent | late | on leave | holiday | incomplete | missed punch'],
                'approval' => ['type' => 'string', 'description' => 'awaiting review | approved | rejected'],
            ],
            'permission' => ['attendance.view', 'attendance.manage'],
            'module' => 'HRM',
            'handler' => 't_attendance_daily_log',
        ],
        'attendance_event_log' => [
            'description' => 'The raw punch feed — every clock-in, break start/end and clock-out with where it came from (web clock, mobile app, kiosk, biometric device, card reader or manual entry). Filter by employee, punch kind, source or date range. Requires attendance.view.',
            'parameters' => [
                'employee' => ['type' => 'string'],
                'kind' => ['type' => 'string', 'description' => 'clock-in | break start | break end | clock-out'],
                'source' => ['type' => 'string', 'description' => 'web | mobile | kiosk | biometric | card reader | manual'],
                'from' => ['type' => 'string'],
                'to' => ['type' => 'string'],
            ],
            'permission' => ['attendance.view', 'attendance.manage'],
            'module' => 'HRM',
            'handler' => 't_attendance_event_log',
        ],
        'attendance_corrections' => [
            'description' => 'The attendance corrections review queue — requests to fix a missing punch, adjust a time, override a day\'s status or add a manual entry. Shows who asked, what they want changed, the reason and where it stands. Filter by employee, review state or date range. Requires attendance.correction.view.',
            'parameters' => [
                'employee' => ['type' => 'string'],
                'status' => ['type' => 'string', 'description' => 'pending | approved | rejected'],
                'from' => ['type' => 'string'],
                'to' => ['type' => 'string'],
            ],
            'permission' => ['attendance.correction.view', 'attendance.manage'],
            'module' => 'HRM',
            'handler' => 't_attendance_corrections',
        ],
        'attendance_exceptions' => [
            'description' => 'The attendance exceptions queue — anomalies the system flagged automatically (missed punches, missing clock-ins/outs, duplicate punches, early leaves, late arrivals, long breaks, punches outside schedule) with severity and whether they are open, resolved or ignored. Filter by employee, state, severity or date range. Requires attendance.exception.view.',
            'parameters' => [
                'employee' => ['type' => 'string'],
                'status' => ['type' => 'string', 'description' => 'open | resolved | ignored — defaults to all'],
                'severity' => ['type' => 'string', 'description' => 'low | medium | high'],
                'from' => ['type' => 'string'],
                'to' => ['type' => 'string'],
            ],
            'permission' => ['attendance.exception.view', 'attendance.manage'],
            'module' => 'HRM',
            'handler' => 't_attendance_exceptions',
        ],
        'attendance_timesheets' => [
            'description' => 'Payroll timesheets — per-employee totals for a period: days present/absent/on leave, worked and overtime hours, and whether the sheet is open, locked for payroll or already exported. Filter by employee, lock state or period. Requires attendance.timesheet.view.',
            'parameters' => [
                'employee' => ['type' => 'string'],
                'lock_status' => ['type' => 'string', 'description' => 'open | locked | exported'],
                'from' => ['type' => 'string', 'description' => 'Period starts on/after Y-m-d'],
                'to' => ['type' => 'string', 'description' => 'Period ends on/before Y-m-d'],
            ],
            'permission' => ['attendance.timesheet.view', 'attendance.manage'],
            'module' => 'HRM',
            'handler' => 't_attendance_timesheets',
        ],
        'employee_attendance_day' => [
            'description' => 'Answer "was X in on this date" — one employee\'s attendance on a single day: the verdict, first-in/last-out, worked/late/overtime minutes and the review state.',
            'parameters' => [
                'employee' => ['type' => 'string', 'required' => true],
                'date' => ['type' => 'string', 'description' => 'Y-m-d — defaults to today'],
            ],
            'permission' => ['attendance.view', 'attendance.manage'],
            'module' => 'HRM',
            'handler' => 't_employee_attendance_day',
        ],

        // ── Review write ───────────────────────────────────────────────
        'review_attendance_correction' => [
            'description' => 'Decide a pending attendance correction — approve or reject it, exactly like the corrections review tab. Identify it by the employee (add the date when several are waiting). Rejection needs a reason. The employee the correction is about can never decide their own — segregation of duties. Requires confirmation.',
            'parameters' => [
                'employee' => ['type' => 'string', 'required' => true, 'description' => 'Name or employee number the correction is about'],
                'date' => ['type' => 'string', 'description' => 'The day the correction targets (Y-m-d) — needed when the employee has several pending'],
                'decision' => ['type' => 'string', 'required' => true, 'description' => 'approve | reject'],
                'reason' => ['type' => 'string', 'description' => 'Required when rejecting'],
            ],
            'permission' => 'attendance.correction.approve',
            'module' => 'HRM',
            'handler' => 't_review_attendance_correction',
        ],
    ];

    // =====================================================================

    private function t_attendance_today(array $a, $user): array
    {
        $res = $this->callAttendanceEndpoint(fn () => app(\App\Http\Controllers\HRMbot\AttendanceDailyController::class)->dashboard());
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $s = $d['summary'] ?? [];
        $events = collect($d['events'] ?? []);
        $feed = self::tbl(
            [$this->col('employee', 'Employee'), $this->col('punch', 'Punch'), $this->col('time', 'Time'), $this->col('source', 'Source')],
            $events->map(fn ($e) => [
                'employee' => trim(($e['employee']['first_name'] ?? '') . ' ' . ($e['employee']['last_name'] ?? '')) ?: '—',
                'punch' => self::ATT_EVENT_TYPE[$e['event_type'] ?? ''] ?? strtolower((string) ($e['event_type'] ?? '—')),
                'time' => $e['event_time'] ?? '—',
                'source' => self::ATT_EVENT_SOURCE[$e['source'] ?? ''] ?? strtolower((string) ($e['source'] ?? '—')),
            ])->all()
        );
        $total = (int) ($s['present'] ?? 0) + (int) ($s['late'] ?? 0) + (int) ($s['absent'] ?? 0)
            + (int) ($s['onLeave'] ?? 0) + (int) ($s['incomplete'] ?? 0);
        return [
            'summary' => "Today so far — {$s['present']} present, {$s['late']} late, {$s['absent']} absent, "
                . "{$s['onLeave']} on leave, {$s['incomplete']} incomplete or missed punch ({$total} tracked).",
            'table' => $feed,
        ];
    }

    private function t_attendance_daily_log(array $a, $user): array
    {
        $params = $this->attDateRangeParams($a);
        if (isset($params['error'])) {
            return $params['error'];
        }
        if (($emp = trim((string) ($a['employee'] ?? ''))) !== '') {
            $pick = $this->pickEmployee($emp);
            if (isset($pick['error'])) {
                return $pick['error'];
            }
            $params['employee_id'] = $pick['employee']->id;
        }
        if (($status = trim((string) ($a['status'] ?? ''))) !== '') {
            $code = $this->attCode($status, self::ATT_DAY_STATUS);
            if (! $code) {
                return ['summary' => "I don't recognise '{$status}' — try present, absent, late, on leave, holiday, incomplete or missed punch."];
            }
            $params['status'] = $code;
        }
        if (($appr = trim((string) ($a['approval'] ?? ''))) !== '') {
            $code = $this->attCode($appr, self::ATT_APPROVAL);
            if (! $code) {
                return ['summary' => "Review state must be awaiting review, approved or rejected — got '{$appr}'."];
            }
            $params['approval_status'] = $code;
        }
        $res = $this->callAttendanceEndpoint(fn () => app(\App\Http\Controllers\HRMbot\AttendanceDailyController::class)
            ->index(Request::create('/api/attendance/daily', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        $table = self::tbl(
            [$this->col('employee', 'Employee'), $this->col('date', 'Date'), $this->col('verdict', 'Verdict'),
             $this->col('in', 'First In'), $this->col('out', 'Last Out'), $this->col('worked', 'Worked'),
             $this->col('late', 'Late'), $this->col('overtime', 'Overtime'), $this->col('review', 'Review')],
            $rows->map(fn ($r) => [
                'employee' => trim(($r['employee']['first_name'] ?? '') . ' ' . ($r['employee']['last_name'] ?? '')) ?: '—',
                'date' => $r['work_date'] ?? '—',
                'verdict' => self::ATT_DAY_STATUS[$r['status'] ?? ''] ?? strtolower((string) ($r['status'] ?? '—')),
                'in' => $r['first_in'] ?? '—',
                'out' => $r['last_out'] ?? '—',
                'worked' => $this->attMinutes($r['worked_minutes'] ?? null),
                'late' => $this->attMinutes($r['late_minutes'] ?? null),
                'overtime' => $this->attMinutes($r['overtime_minutes'] ?? null),
                'review' => self::ATT_APPROVAL[$r['approval_status'] ?? ''] ?? strtolower((string) ($r['approval_status'] ?? '—')),
            ])->all()
        );
        return ['summary' => $rows->count() . ' day' . ($rows->count() === 1 ? '' : 's') . ' on the log.', 'table' => $table];
    }

    private function t_employee_attendance_day(array $a, $user): array
    {
        $pick = $this->pickEmployee((string) ($a['employee'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $employee = $pick['employee'];
        $date = trim((string) ($a['date'] ?? '')) ?: now()->toDateString();
        $res = $this->callAttendanceEndpoint(fn () => app(\App\Http\Controllers\HRMbot\AttendanceDailyController::class)
            ->index(Request::create('/api/attendance/daily', 'GET', [
                'employee_id' => $employee->id, 'from_date' => $date, 'to_date' => $date,
            ])));
        if (is_array($res)) {
            return $res;
        }
        $row = collect($res->getData(true)['data'] ?? [])->first();
        if (! $row) {
            return ['summary' => "No attendance record for {$employee->name} on {$date} — nothing was tracked that day."];
        }
        $verdict = self::ATT_DAY_STATUS[$row['status'] ?? ''] ?? strtolower((string) $row['status']);
        return [
            'summary' => "{$employee->name} on {$date}: {$verdict}"
                . (isset($row['first_in']) ? ", in {$row['first_in']}" : '')
                . (isset($row['last_out']) ? ", out {$row['last_out']}" : '')
                . ', worked ' . $this->attMinutes($row['worked_minutes'] ?? null)
                . (($row['late_minutes'] ?? 0) ? ', ' . $this->attMinutes($row['late_minutes']) . ' late' : '')
                . (($row['overtime_minutes'] ?? 0) ? ', ' . $this->attMinutes($row['overtime_minutes']) . ' overtime' : '')
                . ', ' . (self::ATT_APPROVAL[$row['approval_status'] ?? ''] ?? 'unreviewed') . '.',
            'data' => [
                'date' => $row['work_date'] ?? $date,
                'verdict' => $verdict,
                'first_in' => $row['first_in'] ?? null,
                'last_out' => $row['last_out'] ?? null,
                'worked' => $this->attMinutes($row['worked_minutes'] ?? null),
                'late' => $this->attMinutes($row['late_minutes'] ?? null),
                'overtime' => $this->attMinutes($row['overtime_minutes'] ?? null),
                'review' => self::ATT_APPROVAL[$row['approval_status'] ?? ''] ?? null,
            ],
        ];
    }

    private function t_attendance_event_log(array $a, $user): array
    {
        $params = $this->attDateRangeParams($a);
        if (isset($params['error'])) {
            return $params['error'];
        }
        if (($emp = trim((string) ($a['employee'] ?? ''))) !== '') {
            $pick = $this->pickEmployee($emp);
            if (isset($pick['error'])) {
                return $pick['error'];
            }
            $params['employee_id'] = $pick['employee']->id;
        }
        if (($kind = trim((string) ($a['kind'] ?? ''))) !== '') {
            $code = $this->attCode($kind, self::ATT_EVENT_TYPE);
            if (! $code) {
                return ['summary' => "Punch kind must be clock-in, break start, break end or clock-out — got '{$kind}'."];
            }
            $params['event_type'] = $code;
        }
        if (($src = trim((string) ($a['source'] ?? ''))) !== '') {
            $code = $this->attCode($src, self::ATT_EVENT_SOURCE);
            // Friendly aliases — "card"/"card reader"/"RFID" all mean the card reader.
            if (! $code && in_array(mb_strtolower($src), ['card', 'card reader', 'rfid', 'badge reader'], true)) {
                $code = 'RFID';
            }
            if (! $code) {
                return ['summary' => "Source must be web, mobile, kiosk, biometric, card reader or manual — got '{$src}'."];
            }
            $params['source'] = $code;
        }
        $res = $this->callAttendanceEndpoint(fn () => app(\App\Http\Controllers\HRMbot\AttendanceEventController::class)
            ->index(Request::create('/api/attendance/events', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        $table = self::tbl(
            [$this->col('employee', 'Employee'), $this->col('punch', 'Punch'), $this->col('time', 'Time'),
             $this->col('source', 'Source'), $this->col('verification', 'Verified By')],
            $rows->map(fn ($e) => [
                'employee' => trim(($e['employee']['first_name'] ?? '') . ' ' . ($e['employee']['last_name'] ?? '')) ?: '—',
                'punch' => self::ATT_EVENT_TYPE[$e['event_type'] ?? ''] ?? strtolower((string) ($e['event_type'] ?? '—')),
                'time' => $e['event_time'] ?? '—',
                'source' => self::ATT_EVENT_SOURCE[$e['source'] ?? ''] ?? strtolower((string) ($e['source'] ?? '—')),
                'verification' => self::ATT_VERIFICATION[$e['verification_method'] ?? ''] ?? '—',
            ])->all()
        );
        return ['summary' => $rows->count() . ' punch' . ($rows->count() === 1 ? '' : 'es') . ' found.', 'table' => $table];
    }

    private function t_attendance_corrections(array $a, $user): array
    {
        $params = $this->attDateRangeParams($a);
        if (isset($params['error'])) {
            return $params['error'];
        }
        if (($emp = trim((string) ($a['employee'] ?? ''))) !== '') {
            $pick = $this->pickEmployee($emp);
            if (isset($pick['error'])) {
                return $pick['error'];
            }
            $params['employee_id'] = $pick['employee']->id;
        }
        if (($status = trim((string) ($a['status'] ?? ''))) !== '') {
            $code = $this->attCode($status, ['PENDING' => 'waiting for review', 'APPROVED' => 'approved', 'REJECTED' => 'rejected']);
            if (! $code) {
                return ['summary' => "State must be pending, approved or rejected — got '{$status}'."];
            }
            $params['status'] = $code;
        }
        $res = $this->callAttendanceEndpoint(fn () => app(\App\Http\Controllers\HRMbot\AttendanceCorrectionController::class)
            ->index(Request::create('/api/attendance/corrections', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        $pending = $rows->where('status', 'PENDING')->count();
        $table = self::tbl(
            [$this->col('employee', 'Employee'), $this->col('ask', 'Requested Change'), $this->col('for', 'For Date'),
             $this->col('reason', 'Reason'), $this->col('state', 'State')],
            $rows->map(fn ($c) => [
                'employee' => trim(($c['employee']['first_name'] ?? '') . ' ' . ($c['employee']['last_name'] ?? '')) ?: '—',
                'ask' => $this->correctionAsk($c),
                'for' => $c['target_date'] ?? '—',
                'reason' => mb_strimwidth((string) ($c['reason'] ?? '—'), 0, 60, '…'),
                'state' => match ($c['status'] ?? '') {
                    'PENDING' => 'waiting for review',
                    'APPROVED' => 'approved',
                    'REJECTED' => 'rejected',
                    default => strtolower((string) ($c['status'] ?? '—')),
                },
            ])->all()
        );
        return [
            'summary' => $rows->count() . ' correction' . ($rows->count() === 1 ? '' : 's')
                . ($pending ? " — {$pending} still waiting for review." : '.'),
            'table' => $table,
        ];
    }

    private function t_attendance_exceptions(array $a, $user): array
    {
        $params = $this->attDateRangeParams($a);
        if (isset($params['error'])) {
            return $params['error'];
        }
        if (($emp = trim((string) ($a['employee'] ?? ''))) !== '') {
            $pick = $this->pickEmployee($emp);
            if (isset($pick['error'])) {
                return $pick['error'];
            }
            $params['employee_id'] = $pick['employee']->id;
        }
        if (($status = trim((string) ($a['status'] ?? ''))) !== '') {
            $code = $this->attCode($status, ['OPEN' => 'open', 'RESOLVED' => 'resolved', 'IGNORED' => 'ignored']);
            if (! $code) {
                return ['summary' => "State must be open, resolved or ignored — got '{$status}'."];
            }
            $params['status'] = $code;
        }
        if (($sev = trim((string) ($a['severity'] ?? ''))) !== '') {
            $code = $this->attCode($sev, ['LOW' => 'low', 'MEDIUM' => 'medium', 'HIGH' => 'high']);
            if (! $code) {
                return ['summary' => "Severity must be low, medium or high — got '{$sev}'."];
            }
            $params['severity'] = $code;
        }
        $res = $this->callAttendanceEndpoint(fn () => app(\App\Http\Controllers\HRMbot\AttendanceExceptionController::class)
            ->index(Request::create('/api/attendance/exceptions', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        $open = $rows->where('status', 'OPEN')->count();
        $table = self::tbl(
            [$this->col('employee', 'Employee'), $this->col('flag', 'Flagged For'), $this->col('date', 'Date'),
             $this->col('severity', 'Severity'), $this->col('state', 'State')],
            $rows->map(fn ($x) => [
                'employee' => trim(($x['employee']['first_name'] ?? '') . ' ' . ($x['employee']['last_name'] ?? '')) ?: '—',
                'flag' => self::ATT_EXCEPTION_TYPE[$x['exception_type'] ?? ''] ?? strtolower(str_replace('_', ' ', (string) ($x['exception_type'] ?? '—'))),
                'date' => $x['exception_date'] ?? '—',
                'severity' => strtolower((string) ($x['severity'] ?? '—')),
                'state' => strtolower((string) ($x['status'] ?? '—')),
            ])->all()
        );
        return [
            'summary' => $rows->count() . ' exception' . ($rows->count() === 1 ? '' : 's')
                . ($open ? " — {$open} still open." : '.'),
            'table' => $table,
        ];
    }

    private function t_attendance_timesheets(array $a, $user): array
    {
        $params = $this->attDateRangeParams($a);
        if (isset($params['error'])) {
            return $params['error'];
        }
        if (($emp = trim((string) ($a['employee'] ?? ''))) !== '') {
            $pick = $this->pickEmployee($emp);
            if (isset($pick['error'])) {
                return $pick['error'];
            }
            $params['employee_id'] = $pick['employee']->id;
        }
        if (($ls = trim((string) ($a['lock_status'] ?? ''))) !== '') {
            $code = $this->attCode($ls, self::ATT_TIMESHEET_LOCK);
            if (! $code) {
                return ['summary' => "Lock state must be open, locked or exported — got '{$ls}'."];
            }
            $params['lock_status'] = $code;
        }
        $res = $this->callAttendanceEndpoint(fn () => app(\App\Http\Controllers\HRMbot\AttendanceTimesheetController::class)
            ->index(Request::create('/api/attendance/timesheets', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        $table = self::tbl(
            [$this->col('employee', 'Employee'), $this->col('period', 'Period'), $this->col('present', 'Present'),
             $this->col('absent', 'Absent'), $this->col('leave', 'On Leave'), $this->col('worked', 'Worked'),
             $this->col('overtime', 'Overtime'), $this->col('state', 'State')],
            $rows->map(fn ($t) => [
                'employee' => trim(($t['employee']['first_name'] ?? '') . ' ' . ($t['employee']['last_name'] ?? '')) ?: '—',
                'period' => ($t['period_start'] ?? '?') . ' → ' . ($t['period_end'] ?? '?'),
                'present' => $t['days_present'] ?? 0,
                'absent' => $t['days_absent'] ?? 0,
                'leave' => $t['days_on_leave'] ?? 0,
                'worked' => $this->attMinutes($t['total_worked_minutes'] ?? null),
                'overtime' => $this->attMinutes($t['total_overtime_minutes'] ?? null),
                'state' => self::ATT_TIMESHEET_LOCK[$t['lock_status'] ?? ''] ?? strtolower((string) ($t['lock_status'] ?? '—')),
            ])->all()
        );
        return ['summary' => $rows->count() . ' timesheet' . ($rows->count() === 1 ? '' : 's') . '.', 'table' => $table];
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /** English or raw → backend code, for filter params. */
    private function attCode(string $ref, array $map): ?string
    {
        $ref = mb_strtolower(trim($ref));
        foreach ($map as $code => $english) {
            if ($ref === mb_strtolower($code) || $ref === mb_strtolower($english)) {
                return $code;
            }
        }
        return null;
    }

    private function attDateRangeParams(array $a): array
    {
        $params = [];
        if (($f = trim((string) ($a['from'] ?? ''))) !== '') {
            $params['from_date'] = $f;
        }
        if (($t = trim((string) ($a['to'] ?? ''))) !== '') {
            $params['to_date'] = $t;
        }
        return $params;
    }

    /** Minutes → "7h 45m" (plain words the user reads). */
    private function attMinutes($minutes): string
    {
        $m = (int) $minutes;
        if ($m <= 0) {
            return '0m';
        }
        $h = intdiv($m, 60);
        $rem = $m % 60;
        return $h ? "{$h}h {$rem}m" : "{$rem}m";
    }

    /** What a correction is asking for, in a sentence fragment. */
    private function correctionAsk(array $c): string
    {
        $type = self::ATT_CORRECTION_TYPE[$c['correction_type'] ?? ''] ?? 'a correction';
        $event = self::ATT_EVENT_TYPE[$c['requested_event_type'] ?? ''] ?? null;
        $time = isset($c['requested_time']) ? substr((string) $c['requested_time'], 0, 16) : null;
        $status = self::ATT_DAY_STATUS[$c['requested_status'] ?? ''] ?? null;

        return match ($c['correction_type'] ?? '') {
            'STATUS_OVERRIDE' => "mark the day " . ($status ?? 'differently'),
            'MISSING_PUNCH', 'TIME_ADJUSTMENT', 'MANUAL_ENTRY' => $type
                . ($event ? " — {$event}" : '') . ($time ? " at {$time}" : ''),
            default => $type,
        };
    }

    // =====================================================================
    // Correction review — approve/reject with SoD + confirm
    // =====================================================================

    private function t_review_attendance_correction(array $a, $user): array
    {
        $decision = strtolower(trim((string) ($a['decision'] ?? '')));
        if (! in_array($decision, ['approve', 'reject'], true)) {
            return ['summary' => 'Decision must be approve or reject.'];
        }
        $reason = trim((string) ($a['reason'] ?? ''));
        if ($decision === 'reject' && $reason === '') {
            return ['summary' => 'A rejection needs a reason — ask the reviewer for it.'];
        }

        $pick = $this->pickEmployee((string) ($a['employee'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $emp = $pick['employee'];

        $q = \App\Models\HRMbot\AttendanceCorrection::where('status', 'PENDING')
            ->where('employee_id', $emp->id);
        $date = trim((string) ($a['date'] ?? ''));
        if ($date !== '') {
            $q->whereDate('target_date', $date);
        }
        $pending = $q->orderBy('target_date')->get();

        if ($pending->isEmpty()) {
            return ['summary' => "No correction waiting for review for {$emp->first_name} {$emp->last_name}"
                . ($date !== '' ? " on {$date}" : '') . '.'];
        }
        if ($pending->count() > 1) {
            $lines = $pending->map(fn ($c) => "{$c->target_date} — {$this->correctionAsk($c->toArray())}")->implode('; ');
            return ['summary' => "{$emp->first_name} {$emp->last_name} has {$pending->count()} corrections waiting — give me the date of the one to decide: {$lines}."];
        }
        $correction = $pending->first();
        $ask = $this->correctionAsk($correction->toArray());
        $who = "{$emp->first_name} {$emp->last_name}";
        $for = (string) $correction->target_date;

        // SoD — the person the correction is about can never decide it,
        // matching every other HRM approval chain in the system.
        if ((int) ($emp->user_id ?? 0) === (int) $user->id) {
            return ['summary' => "This correction is about your own attendance — another approver has to decide it."];
        }

        $scope = "att-corr:{$correction->id}:{$decision}";
        if (! self::confirmTokenValid($a, 'review_attendance_correction', $scope, $user)) {
            $effects = $decision === 'approve'
                ? ($correction->requested_event_type && $correction->requested_time
                    ? ' Approving stamps the punch, recalculates the day' . ($correction->exception_id ? ' and resolves the flag it answered' : '') . '.'
                    : ' Approving marks the day as requested, recalculates it' . ($correction->exception_id ? ' and resolves the flag it answered' : '') . '.')
                : ' Rejecting leaves the day untouched.';
            return [
                'summary' => "About to {$decision} {$who}'s correction for {$for} — {$ask}. Reason given: "
                    . mb_strimwidth((string) ($correction->reason ?? '—'), 0, 80, '…') . '.'
                    . ($decision === 'reject' ? " Rejection reason: {$reason}." : '')
                    . $effects
                    . ' Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->attendancePending($user, 'review_attendance_correction', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $correction = \App\Models\HRMbot\AttendanceCorrection::find($correction->id);
        if (! $correction || $correction->status !== 'PENDING') {
            return ['summary' => "That correction was already decided — check the queue with attendance_corrections."];
        }
        $req = Request::create("/api/attendance/corrections/{$correction->id}/" . ($decision === 'reject' ? 'reject' : 'approve'), 'POST',
            $decision === 'reject' ? ['rejection_reason' => $reason] : []);
        $res = $this->callAttendanceEndpoint(fn () => app(\App\Http\Controllers\HRMbot\AttendanceCorrectionController::class)
            ->{$decision === 'reject' ? 'reject' : 'approve'}($req, $correction));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => $decision === 'approve'
            ? "Approved {$who}'s correction for {$for} ({$ask}) — the day is being recalculated" . ($correction->exception_id ? ' and the flag it answered is resolved.' : '.')
            : "Rejected {$who}'s correction for {$for} ({$ask}) — the day stays as it was."];
    }

    private function callAttendanceEndpoint(callable $fn): \Symfony\Component\HttpFoundation\Response|array
    {
        return $this->callPurchaseEndpoint($fn);
    }

    private function attendancePending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-attendance-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingAttendanceConfirmation($user): ?array
    {
        $pending = Cache::get('assist-attendance-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id
            || (int) $token['company_id'] !== (int) session('current_company_id')
            || $token['tool'] !== $pending['tool']) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }
}
