<?php

namespace Modules\Assistant\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;
use App\Models\HRMbot\EmployeeShiftAssignment;
use App\Models\HRMbot\ShiftDefinition;

/**
 * Shift definitions + employee shift assignments — replays the same
 * controller endpoints the Shift Definitions / Shift Assignments pages
 * call, so validation, audit writes and scoping are identical.
 *
 * English-only output: the backend codes (POSITIVE/NEGATIVE/OVERTIME_ONLY,
 * days as integers, overnight flag) are translated to plain language
 * before they reach the user.
 */
trait ShiftTools
{
    private const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    private const RECORDING_METHODS = [
        'POSITIVE' => 'records every punch',
        'NEGATIVE' => 'records exceptions only (a missed punch does not count against them)',
        'OVERTIME_ONLY' => 'records overtime only',
    ];

    private const SHIFT_TOOLS = [
        // ── Reads ──────────────────────────────────────────────────────
        'shift_definitions' => [
            'description' => 'List/search shift definitions — the reusable work-time templates (name, start, end, overnight, grace, break, active). Filter by name text or active-only. Requires an attendance read grant.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Name fragment'],
                'active_only' => ['type' => 'boolean', 'description' => 'When true, only active shifts'],
            ],
            'permission' => ['attendance.view', 'attendance.shift.manage', 'attendance.assignment.manage'],
            'module' => 'HRM',
            'handler' => 't_shift_definitions',
        ],
        'get_shift' => [
            'description' => 'Detail one shift definition — times, overnight, grace, break, status, plus who is currently assigned to it. Requires an attendance read grant.',
            'parameters' => [
                'shift' => ['type' => 'string', 'required' => true, 'description' => 'Shift name'],
            ],
            'permission' => ['attendance.view', 'attendance.shift.manage', 'attendance.assignment.manage'],
            'module' => 'HRM',
            'handler' => 't_get_shift',
        ],
        'shift_assignments' => [
            'description' => 'List employee shift assignments — who works which shift, from when, on which days, with which recording method. Filter by employee, shift, day of week, or currently-active only.',
            'parameters' => [
                'employee' => ['type' => 'string', 'description' => 'Name or employee number'],
                'shift' => ['type' => 'string', 'description' => 'Shift name'],
                'day' => ['type' => 'string', 'description' => 'e.g. "monday" — only assignments covering that day'],
                'active_only' => ['type' => 'boolean', 'description' => 'When true, only assignments still in effect'],
            ],
            'permission' => ['attendance.view', 'attendance.assignment.manage'],
            'module' => 'HRM',
            'handler' => 't_shift_assignments',
        ],
        'employee_shift' => [
            'description' => 'Answer "what shift is X on" — the employee\'s current and upcoming shift assignments in plain language.',
            'parameters' => [
                'employee' => ['type' => 'string', 'required' => true, 'description' => 'Name or employee number'],
            ],
            'permission' => ['attendance.view', 'attendance.assignment.manage'],
            'module' => 'HRM',
            'handler' => 't_employee_shift',
        ],
        'get_shift_policy' => [
            'description' => 'Explain how shifts work in plain English — definitions vs assignments, day patterns, overnight shifts, grace and break minutes, and the three recording methods.',
            'parameters' => [],
            'permission' => ['attendance.view', 'attendance.shift.manage', 'attendance.assignment.manage'],
            'module' => 'HRM',
            'handler' => 't_get_shift_policy',
        ],

        // ── Shift definition writes ────────────────────────────────────
        'create_shift' => [
            'description' => 'Create a shift definition — name, start + end time (24h "HH:MM"), whether it runs past midnight, grace minutes before a punch counts as late, and break minutes. Preview first → confirm_token → replayed through the same endpoint as the New Shift form. Requires attendance.shift.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'start' => ['type' => 'string', 'required' => true, 'description' => 'Start time, e.g. "08:00" or "8am"'],
                'end' => ['type' => 'string', 'required' => true, 'description' => 'End time, e.g. "17:00" or "5pm"'],
                'overnight' => ['type' => 'boolean', 'description' => 'True when the shift ends the next day'],
                'grace_minutes' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 120],
                'break_minutes' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 480],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'attendance.shift.manage',
            'module' => 'HRM',
            'handler' => 't_create_shift',
        ],
        'update_shift' => [
            'description' => 'Edit a shift definition — rename, change times, overnight, grace, break, or deactivate/reactivate it. Deactivating hides it from new assignments; existing assignments keep working. Preview → confirm_token. Requires attendance.shift.manage.',
            'parameters' => [
                'shift' => ['type' => 'string', 'required' => true],
                'name' => ['type' => 'string'],
                'start' => ['type' => 'string'],
                'end' => ['type' => 'string'],
                'overnight' => ['type' => 'boolean'],
                'grace_minutes' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 120],
                'break_minutes' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 480],
                'active' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'attendance.shift.manage',
            'module' => 'HRM',
            'handler' => 't_update_shift',
        ],
        'delete_shift' => [
            'description' => 'Delete a shift definition — soft-delete (it stays recoverable in history); existing assignments keep their reference. It can no longer be assigned to anyone. Preview → confirm_token. Requires attendance.shift.manage.',
            'parameters' => [
                'shift' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'attendance.shift.manage',
            'module' => 'HRM',
            'handler' => 't_delete_shift',
        ],

        // ── Assignment writes ──────────────────────────────────────────
        'assign_shift' => [
            'description' => 'Assign a shift to an employee — shift name, start date, optional end date, which weekdays it applies to (default every day), and the recording method (all punches / exceptions only / overtime only). Only active shifts can be assigned. Preview → confirm_token → same endpoint as the Assign Shift form. Requires attendance.assignment.manage.',
            'parameters' => [
                'employee' => ['type' => 'string', 'required' => true],
                'shift' => ['type' => 'string', 'required' => true],
                'from' => ['type' => 'string', 'required' => true, 'description' => 'First day the shift applies, Y-m-d'],
                'to' => ['type' => 'string', 'description' => 'Last day — omit for open-ended'],
                'days' => ['type' => 'array', 'description' => 'Weekday names e.g. ["monday","tuesday"] — omit for every day'],
                'recording' => ['type' => 'string', 'description' => '"all punches" (default), "exceptions only" or "overtime only"'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'attendance.assignment.manage',
            'module' => 'HRM',
            'handler' => 't_assign_shift',
        ],
        'update_shift_assignment' => [
            'description' => 'Change an existing assignment — move to a different shift, adjust dates, weekdays or recording method. Identify it by employee (+ shift if they have several). Preview → confirm_token. Requires attendance.assignment.manage.',
            'parameters' => [
                'employee' => ['type' => 'string', 'required' => true],
                'current_shift' => ['type' => 'string', 'description' => 'The assignment\'s current shift — needed when the employee has several'],
                'shift' => ['type' => 'string', 'description' => 'Move them onto this shift'],
                'from' => ['type' => 'string'],
                'to' => ['type' => 'string', 'description' => 'Set to "none" to make it open-ended'],
                'days' => ['type' => 'array', 'description' => 'New weekday set — omit to keep, use ["every day"] to clear'],
                'recording' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'attendance.assignment.manage',
            'module' => 'HRM',
            'handler' => 't_update_shift_assignment',
        ],
        'end_shift_assignment' => [
            'description' => 'End an employee\'s shift assignment — deletes the assignment row (the same as End/Delete on the assignments page). To keep history prefer setting an end date via update_shift_assignment instead. Preview → confirm_token. Requires attendance.assignment.manage.',
            'parameters' => [
                'employee' => ['type' => 'string', 'required' => true],
                'shift' => ['type' => 'string', 'description' => 'Which assignment, when the employee has several'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'attendance.assignment.manage',
            'module' => 'HRM',
            'handler' => 't_end_shift_assignment',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_shift_definitions(array $a, $user): array
    {
        $params = array_filter([
            'search' => trim((string) ($a['search'] ?? '')) ?: null,
            'is_active' => ! empty($a['active_only']) ? 1 : null,
        ], fn ($v) => $v !== null);
        $res = $this->callShiftEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ShiftDefinitionController::class)
            ->index(Request::create('/api/shift-definitions', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        $table = self::tbl(
            [$this->col('name', 'Shift'), $this->col('time', 'Time'), $this->col('overnight', 'Overnight'), $this->col('grace', 'Grace'), $this->col('break', 'Break'), $this->col('status', 'Status')],
            $rows->map(fn ($s) => [
                'name' => $s['name'],
                'time' => $this->shiftTimeRange($s),
                'overnight' => ! empty($s['crosses_midnight']) ? 'yes' : 'no',
                'grace' => ($s['grace_minutes'] ?? 0) . ' min',
                'break' => ($s['break_duration_minutes'] ?? 0) . ' min',
                'status' => ! empty($s['is_active']) ? 'active' : 'inactive',
            ])->all()
        );
        return [
            'summary' => $rows->count() . ' shift' . ($rows->count() === 1 ? '' : 's') . ' found.',
            'table' => $table,
        ];
    }

    private function t_get_shift(array $a, $user): array
    {
        $pick = $this->pickShift((string) ($a['shift'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $shift = $pick['shift'];
        $assigned = EmployeeShiftAssignment::with('employee:id,first_name,last_name,employee_number')
            ->where('shift_definition_id', $shift->id)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', now()->toDateString()))
            ->orderBy('effective_from')->limit(50)->get();
        $roster = $assigned->map(fn ($r) => trim(($r->employee?->first_name ?? '') . ' ' . ($r->employee?->last_name ?? '')))->filter()->values()->all();
        return [
            'summary' => "'{$shift->name}' — {$this->shiftTimeRange($shift->toArray())}"
                . (! empty($shift->crosses_midnight) ? ', runs past midnight' : '')
                . ', ' . ($shift->grace_minutes ?? 0) . ' min late-grace, ' . ($shift->break_duration_minutes ?? 0) . ' min break'
                . ', ' . (! empty($shift->is_active) ? 'active' : 'inactive — hidden from new assignments') . '. '
                . count($roster) . ' employee' . (count($roster) === 1 ? ' is' : 's are') . ' currently on it.',
            'data' => [
                'name' => $shift->name,
                'time' => $this->shiftTimeRange($shift->toArray()),
                'overnight' => (bool) $shift->crosses_midnight,
                'grace' => ($shift->grace_minutes ?? 0) . ' min',
                'break' => ($shift->break_duration_minutes ?? 0) . ' min',
                'active' => (bool) $shift->is_active,
                'currently_assigned' => $roster,
            ],
        ];
    }

    private function t_shift_assignments(array $a, $user): array
    {
        $params = [];
        if (($emp = trim((string) ($a['employee'] ?? ''))) !== '') {
            $pick = $this->pickEmployee($emp);
            if (isset($pick['error'])) {
                return $pick['error'];
            }
            $params['employee_id'] = $pick['employee']->id;
        }
        if (($sref = trim((string) ($a['shift'] ?? ''))) !== '') {
            $pick = $this->pickShift($sref);
            if (isset($pick['error'])) {
                return $pick['error'];
            }
            $params['shift_definition_id'] = $pick['shift']->id;
        }
        if (($day = trim((string) ($a['day'] ?? ''))) !== '') {
            $d = $this->shiftDay($day);
            if ($d === null) {
                return ['summary' => "I don't recognise '{$day}' as a weekday — try monday, tuesday, …, sunday."];
            }
            $params['day_of_week'] = $d;
        }
        if (! empty($a['active_only'])) {
            $params['active'] = 1;
        }
        $res = $this->callShiftEndpoint(fn () => app(\App\Http\Controllers\HRMbot\EmployeeShiftAssignmentController::class)
            ->index(Request::create('/api/shift-assignments', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        $table = self::tbl(
            [$this->col('employee', 'Employee'), $this->col('shift', 'Shift'), $this->col('dates', 'Applies'), $this->col('days', 'Days'), $this->col('recording', 'Recording')],
            $rows->map(fn ($r) => [
                'employee' => trim(($r['employee']['first_name'] ?? '') . ' ' . ($r['employee']['last_name'] ?? '')) ?: '—',
                'shift' => $r['shift_definition']['name'] ?? '—',
                'dates' => ($r['effective_from'] ?? '?') . ' → ' . ($r['effective_to'] ?? 'open'),
                'days' => $this->shiftDaysLabel($r['days_of_week'] ?? null),
                'recording' => self::RECORDING_METHODS[$r['recording_method'] ?? 'POSITIVE'] ?? 'records every punch',
            ])->all()
        );
        return [
            'summary' => $rows->count() . ' shift assignment' . ($rows->count() === 1 ? '' : 's') . '.',
            'table' => $table,
        ];
    }

    private function t_employee_shift(array $a, $user): array
    {
        $pick = $this->pickEmployee((string) ($a['employee'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $employee = $pick['employee'];
        $today = now()->toDateString();
        $rows = EmployeeShiftAssignment::with('shiftDefinition')
            ->where('employee_id', $employee->id)
            ->orderBy('effective_from')->get();
        if ($rows->isEmpty()) {
            return ['summary' => "{$employee->name} has no shift assignments — they're not on any schedule."];
        }
        $current = $rows->filter(fn ($r) => $r->effective_from->toDateString() <= $today
            && (! $r->effective_to || $r->effective_to->toDateString() >= $today));
        $upcoming = $rows->filter(fn ($r) => $r->effective_from->toDateString() > $today);
        $past = $rows->count() - $current->count() - $upcoming->count();
        $fmt = fn ($r) => "'{$r->shiftDefinition?->name}' ({$this->shiftTimeRange($r->shiftDefinition?->toArray() ?? [])}, {$this->shiftDaysLabel($r->days_of_week)})";
        $parts = [];
        if ($current->isNotEmpty()) {
            $parts[] = 'currently on ' . $current->map($fmt)->implode(' and ');
        }
        if ($upcoming->isNotEmpty()) {
            $parts[] = 'upcoming: ' . $upcoming->map(fn ($r) => $fmt($r) . ' from ' . $r->effective_from->toDateString())->implode('; ');
        }
        return [
            'summary' => "{$employee->name} is " . implode('; ', $parts)
                . ($past ? " ({$past} ended assignment" . ($past === 1 ? '' : 's') . ' in history)' : '') . '.',
        ];
    }

    private function t_get_shift_policy(array $a, $user): array
    {
        return [
            'summary' => 'How shifts work — definitions are reusable templates; assignments attach an employee to one for a period.',
            'data' => [
                'definition' => 'A named template — start + end time, whether it runs past midnight, minutes of grace before a punch counts as late, and paid-break minutes. Deactivating one hides it from new assignments without touching anyone already on it.',
                'assignment' => 'Links an employee to a shift between two dates (the end may be open). It applies every day, or only the weekdays you pick — an empty day selection means every day.',
                'recording' => 'Three methods: records every punch (the default — normal attendance tracking), records exceptions only (the employee is trusted — only deviations are noted), or records overtime only (regular hours are assumed, only overtime is tracked).',
                'overnight' => 'Mark a shift as running past midnight when the end time falls on the next day (e.g. 22:00 to 06:00) so late-night punches land on the right working day.',
            ],
        ];
    }

    // =====================================================================
    // Shift definition writes
    // =====================================================================

    /** Build the validated payload; returns [payload, problem]. */
    private function shiftPayload(array $a, ?ShiftDefinition $existing = null): array
    {
        $payload = [];
        $problems = [];
        if (($v = trim((string) ($a['name'] ?? ''))) !== '') {
            $payload['name'] = $v;
        } elseif (! $existing) {
            $problems[] = 'a name';
        }
        foreach (['start' => 'start_time', 'end' => 'end_time'] as $arg => $field) {
            if (isset($a[$arg])) {
                $t = $this->shiftTime((string) $a[$arg]);
                if ($t === null) {
                    return [null, "I can't read '{$a[$arg]}' as a time — use 24-hour \"HH:MM\" (e.g. 08:00, 17:30)."];
                }
                $payload[$field] = $t;
            } elseif (! $existing) {
                $problems[] = 'a ' . ($arg === 'start' ? 'start' : 'end') . ' time';
            }
        }
        if (isset($a['overnight'])) {
            $payload['crosses_midnight'] = (bool) $a['overnight'];
        }
        if (isset($a['grace_minutes'])) {
            $payload['grace_minutes'] = (int) $a['grace_minutes'];
        }
        if (isset($a['break_minutes'])) {
            $payload['break_duration_minutes'] = (int) $a['break_minutes'];
        }
        if (isset($a['active'])) {
            $payload['is_active'] = (bool) $a['active'];
        }
        return [$payload, $problems === [] ? null : 'Missing ' . implode(' and ', $problems) . '.'];
    }

    private function t_create_shift(array $a, $user): array
    {
        [$payload, $err] = $this->shiftPayload($a);
        if ($err) {
            return ['summary' => $err];
        }
        $scope = 'shift-create:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_shift', $scope, $user)) {
            return [
                'summary' => "About to create shift '{$payload['name']}' ({$payload['start_time']} → {$payload['end_time']}"
                    . (! empty($payload['crosses_midnight']) ? ', overnight' : '') . ', '
                    . ($payload['grace_minutes'] ?? 0) . ' min grace, ' . ($payload['break_duration_minutes'] ?? 0) . ' min break). '
                    . 'Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->shiftPending($user, 'create_shift', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callShiftEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ShiftDefinitionController::class)
            ->store(Request::create('/api/shift-definitions', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $st = $d['start_time'] ?? $payload['start_time'];
        $en = $d['end_time'] ?? $payload['end_time'];
        return ['summary' => "Shift '{$payload['name']}' created ({$st} → {$en}, active) — assign it with assign_shift."];
    }

    private function t_update_shift(array $a, $user): array
    {
        $pick = $this->pickShift((string) ($a['shift'] ?? ''), includeInactive: true);
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $shift = $pick['shift'];
        [$delta, $err] = $this->shiftPayload($a, $shift);
        if ($err) {
            return ['summary' => $err];
        }
        if ($delta === []) {
            return ['summary' => 'Give me at least one change — name, times, overnight, grace, break or active.'];
        }
        // The form validates the full record — merge over existing values.
        $payload = array_merge([
            'name' => $shift->name,
            'start_time' => substr((string) $shift->start_time, 0, 5),
            'end_time' => substr((string) $shift->end_time, 0, 5),
            'crosses_midnight' => (bool) $shift->crosses_midnight,
            'grace_minutes' => (int) $shift->grace_minutes,
            'break_duration_minutes' => (int) $shift->break_duration_minutes,
            'is_active' => (bool) $shift->is_active,
        ], $delta);
        $scope = "shift-upd:{$shift->id}:" . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_shift', $scope, $user)) {
            return [
                'summary' => "About to update shift '{$shift->name}' → '{$payload['name']}' {$payload['start_time']} → {$payload['end_time']}"
                    . (! empty($payload['crosses_midnight']) ? ', overnight' : '')
                    . (isset($delta['is_active']) ? ($delta['is_active'] ? ', reactivated' : ', DEACTIVATED — hidden from new assignments') : '')
                    . '. Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->shiftPending($user, 'update_shift', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callShiftEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ShiftDefinitionController::class)
            ->update(Request::create("/api/shift-definitions/{$shift->id}", 'PUT', $payload), $shift));
        if (is_array($res)) {
            return $res;
        }
        $fresh = $shift->fresh();
        return ['summary' => "Shift '{$fresh?->name}' updated — {$this->shiftTimeRange($fresh?->toArray() ?? [])}, " . ($fresh?->is_active ? 'active' : 'inactive') . '.'];
    }

    private function t_delete_shift(array $a, $user): array
    {
        $pick = $this->pickShift((string) ($a['shift'] ?? ''), includeInactive: true);
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $shift = $pick['shift'];
        $scope = "shift-del:{$shift->id}";
        if (! self::confirmTokenValid($a, 'delete_shift', $scope, $user)) {
            return [
                'summary' => "About to delete shift '{$shift->name}' — employees already on it keep their schedule history, but nobody new can be assigned. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->shiftPending($user, 'delete_shift', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callShiftEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ShiftDefinitionController::class)
            ->destroy($shift));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Shift '{$shift->name}' deleted."];
    }

    // =====================================================================
    // Assignment writes
    // =====================================================================

    private function t_assign_shift(array $a, $user): array
    {
        $ep = $this->pickEmployee((string) ($a['employee'] ?? ''));
        if (isset($ep['error'])) {
            return $ep['error'];
        }
        $employee = $ep['employee'];
        $sp = $this->pickShift((string) ($a['shift'] ?? ''));
        if (isset($sp['error'])) {
            return $sp['error'];
        }
        $shift = $sp['shift'];
        if (! $shift->is_active) {
            return ['summary' => "'{$shift->name}' is inactive — it can't be assigned. Reactivate it first with update_shift."];
        }
        [$payload, $err] = $this->assignmentPayload($a, $employee, $shift);
        if ($err) {
            return ['summary' => $err];
        }
        $scope = "shift-assign:{$employee->id}:{$shift->id}:" . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'assign_shift', $scope, $user)) {
            return [
                'summary' => "About to put {$employee->name} on '{$shift->name}' ({$this->shiftTimeRange($shift->toArray())})"
                    . " from {$payload['effective_from']}" . (isset($payload['effective_to']) ? " to {$payload['effective_to']}" : ' open-ended')
                    . ", {$this->shiftDaysLabel($payload['days_of_week'] ?? null)}"
                    . ', ' . self::RECORDING_METHODS[$payload['recording_method'] ?? 'POSITIVE']
                    . '. Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->shiftPending($user, 'assign_shift', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callShiftEndpoint(fn () => app(\App\Http\Controllers\HRMbot\EmployeeShiftAssignmentController::class)
            ->store(Request::create('/api/shift-assignments', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$employee->name} is now on '{$shift->name}' from {$payload['effective_from']} — {$this->shiftDaysLabel($payload['days_of_week'] ?? null)}."];
    }

    private function t_update_shift_assignment(array $a, $user): array
    {
        $pick = $this->pickAssignment($a);
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        ['employee' => $employee, 'assignment' => $assignment] = $pick;
        $payload = [
            'employee_id' => $assignment->employee_id,
            'shift_definition_id' => $assignment->shift_definition_id,
            'effective_from' => $assignment->effective_from->toDateString(),
            'effective_to' => $assignment->effective_to?->toDateString(),
            'days_of_week' => $assignment->days_of_week,
            'recording_method' => $assignment->recording_method,
        ];
        $changes = [];
        if (($sref = trim((string) ($a['shift'] ?? ''))) !== '') {
            $sp = $this->pickShift($sref);
            if (isset($sp['error'])) {
                return $sp['error'];
            }
            if (! $sp['shift']->is_active && $sp['shift']->id !== $assignment->shift_definition_id) {
                return ['summary' => "'{$sp['shift']->name}' is inactive — it can't take new assignments."];
            }
            $payload['shift_definition_id'] = $sp['shift']->id;
            $changes[] = "moves to '{$sp['shift']->name}'";
        }
        if (isset($a['from'])) {
            $payload['effective_from'] = (string) $a['from'];
            $changes[] = "starts {$a['from']}";
        }
        if (array_key_exists('to', $a)) {
            $payload['effective_to'] = in_array(mb_strtolower((string) $a['to']), ['none', 'open', 'null', ''], true)
                ? null
                : (string) $a['to'];
            $changes[] = $payload['effective_to'] === null ? 'open-ended' : "ends {$payload['effective_to']}";
        }
        if (array_key_exists('days', $a)) {
            [$days, $derr] = $this->shiftDaysArray((array) $a['days']);
            if ($derr) {
                return ['summary' => $derr];
            }
            $payload['days_of_week'] = $days;
            $changes[] = $this->shiftDaysLabel($days);
        }
        if (($rec = trim((string) ($a['recording'] ?? ''))) !== '') {
            $rm = $this->shiftRecording($rec);
            if ($rm === null) {
                return ['summary' => 'Recording must be "all punches", "exceptions only" or "overtime only".'];
            }
            $payload['recording_method'] = $rm;
            $changes[] = self::RECORDING_METHODS[$rm];
        }
        if ($changes === []) {
            return ['summary' => 'Give me at least one change — a different shift, dates, weekdays or recording method.'];
        }
        $scope = "shift-assign-upd:{$assignment->id}:" . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_shift_assignment', $scope, $user)) {
            return [
                'summary' => "About to change {$employee->name}'s shift assignment — " . implode(', ', $changes)
                    . '. Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->shiftPending($user, 'update_shift_assignment', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callShiftEndpoint(fn () => app(\App\Http\Controllers\HRMbot\EmployeeShiftAssignmentController::class)
            ->update(Request::create("/api/shift-assignments/{$assignment->id}", 'PUT', $payload), $assignment));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$employee->name}'s shift assignment updated — " . implode(', ', $changes) . '.'];
    }

    private function t_end_shift_assignment(array $a, $user): array
    {
        $pick = $this->pickAssignment($a, shiftKey: 'shift');
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        ['employee' => $employee, 'assignment' => $assignment] = $pick;
        $scope = "shift-assign-del:{$assignment->id}";
        if (! self::confirmTokenValid($a, 'end_shift_assignment', $scope, $user)) {
            return [
                'summary' => "About to end {$employee->name}'s '{$assignment->shiftDefinition?->name}' assignment"
                    . " ({$assignment->effective_from->toDateString()} → " . ($assignment->effective_to?->toDateString() ?? 'open') . ')'
                    . ' — the row is deleted outright; to keep history, set an end date with update_shift_assignment instead. '
                    . 'Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->shiftPending($user, 'end_shift_assignment', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callShiftEndpoint(fn () => app(\App\Http\Controllers\HRMbot\EmployeeShiftAssignmentController::class)
            ->destroy($assignment));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$employee->name}'s '{$assignment->shiftDefinition?->name}' assignment has ended."];
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    private function assignmentPayload(array $a, $employee, ShiftDefinition $shift): array
    {
        $payload = [
            'employee_id' => $employee->id,
            'shift_definition_id' => $shift->id,
        ];
        $problems = [];
        if (($f = trim((string) ($a['from'] ?? ''))) !== '') {
            $payload['effective_from'] = $f;
        } else {
            $problems[] = 'a start date';
        }
        if (isset($a['to'])) {
            $payload['effective_to'] = (string) $a['to'];
        }
        if (isset($a['days'])) {
            [$days, $derr] = $this->shiftDaysArray((array) $a['days']);
            if ($derr) {
                return [null, $derr];
            }
            $payload['days_of_week'] = $days;
        }
        if (($rec = trim((string) ($a['recording'] ?? ''))) !== '') {
            $rm = $this->shiftRecording($rec);
            if ($rm === null) {
                return [null, 'Recording must be "all punches", "exceptions only" or "overtime only".'];
            }
            $payload['recording_method'] = $rm;
        }
        return [$payload, $problems === [] ? null : 'Missing ' . implode(' and ', $problems) . '.'];
    }

    /** Locate ONE assignment of an employee — narrowed by shift when ambiguous. */
    private function pickAssignment(array $a, string $shiftKey = 'current_shift'): array
    {
        $ep = $this->pickEmployee((string) ($a['employee'] ?? ''));
        if (isset($ep['error'])) {
            return ['error' => $ep['error']];
        }
        $employee = $ep['employee'];
        $rows = EmployeeShiftAssignment::with('shiftDefinition')->where('employee_id', $employee->id)->get();
        if ($rows->isEmpty()) {
            return ['error' => ['summary' => "{$employee->name} has no shift assignments to change."]];
        }
        $candidates = $rows;
        if (($sref = trim((string) ($a[$shiftKey] ?? ''))) !== '') {
            $candidates = $rows->filter(fn ($r) => str_contains(mb_strtolower($r->shiftDefinition?->name ?? ''), mb_strtolower($sref)))->values();
            if ($candidates->isEmpty()) {
                return ['error' => ['summary' => "None of {$employee->name}'s assignments match '{$sref}'."]];
            }
        }
        // Prefer live/upcoming rows — ended ones are rarely the target.
        $today = now()->toDateString();
        $live = $candidates->filter(fn ($r) => ! $r->effective_to || $r->effective_to->toDateString() >= $today);
        $pool = $live->isNotEmpty() ? $live : $candidates;
        if ($pool->count() > 1) {
            $list = $pool->map(fn ($r) => "'{$r->shiftDefinition?->name}' from {$r->effective_from->toDateString()}")->implode(', ');
            return ['error' => ['summary' => "{$employee->name} has several assignments ({$list}) — tell me which shift." ]];
        }
        return ['employee' => $employee, 'assignment' => $pool->first()];
    }

    private function pickShift(string $ref, bool $includeInactive = false): array
    {
        $ref = trim($ref);
        if ($ref === '') {
            return ['error' => ['summary' => 'Tell me which shift — a name like "Morning Shift" or "Night".']];
        }
        $matches = ShiftDefinition::where('name', 'like', "%{$ref}%")->orderBy('name')->get();
        $exact = $matches->first(fn ($s) => strcasecmp($s->name, $ref) === 0);
        if ($exact) {
            $matches = collect([$exact]);
        }
        if (! $includeInactive) {
            // Prefer active matches — but keep an inactive-only match so the
            // caller can report "inactive" instead of "no such shift".
            $active = $matches->where('is_active', true)->values();
            if ($active->isNotEmpty()) {
                $matches = $active;
            }
        }
        if ($matches->isEmpty()) {
            return ['error' => ['summary' => "No shift matching '{$ref}' — shift_definitions lists them."]];
        }
        if ($matches->count() > 1) {
            return ['error' => ['summary' => "Several shifts match '{$ref}': " . $matches->pluck('name')->implode(', ') . ' — which one?']];
        }
        return ['shift' => $matches->first()];
    }

    /** "monday" → 1 (0=Sunday … 6=Saturday); null when unreadable. */
    private function shiftDay(string $name): ?int
    {
        $name = mb_strtolower(trim($name));
        foreach (self::DAY_NAMES as $i => $full) {
            if ($name === mb_strtolower($full) || $name === mb_strtolower(substr($full, 0, 3))) {
                return $i;
            }
        }
        return ctype_digit($name) && (int) $name >= 0 && (int) $name <= 6 ? (int) $name : null;
    }

    /** ["mon","wed"] → [1,3]; ["every day"] → null. Returns [days, error]. */
    private function shiftDaysArray(array $days): array
    {
        $out = [];
        foreach ($days as $d) {
            $d = (string) $d;
            if (in_array(mb_strtolower(trim($d)), ['every day', 'everyday', 'daily', 'all', 'all days'], true)) {
                return [null, null];
            }
            $i = $this->shiftDay($d);
            if ($i === null) {
                return [null, "I don't recognise '{$d}' as a weekday — use monday…sunday."];
            }
            $out[] = $i;
        }
        return [array_values(array_unique($out)), null];
    }

    private function shiftDaysLabel(?array $days): string
    {
        if (empty($days)) {
            return 'every day';
        }
        $sorted = array_map('intval', $days);
        sort($sorted);
        return implode(', ', array_map(fn ($d) => substr(self::DAY_NAMES[$d] ?? '?', 0, 3), $sorted));
    }

    private function shiftRecording(string $ref): ?string
    {
        $r = mb_strtolower(trim($ref));
        return match (true) {
            str_contains($r, 'exception') || str_contains($r, 'negative') => 'NEGATIVE',
            str_contains($r, 'overtime') => 'OVERTIME_ONLY',
            str_contains($r, 'all') || str_contains($r, 'punch') || str_contains($r, 'positive') => 'POSITIVE',
            default => null,
        };
    }

    private function shiftTime(string $ref): ?string
    {
        $ref = trim($ref);
        if (preg_match('/^\d{1,2}:\d{2}$/', $ref)) {
            [$h, $m] = array_map('intval', explode(':', $ref));
            return $h <= 23 && $m <= 59 ? sprintf('%02d:%02d', $h, $m) : null;
        }
        $ts = strtotime($ref);
        return $ts === false ? null : date('H:i', $ts);
    }

    private function shiftTimeRange(array $s): string
    {
        $fmt = fn ($t) => $t ? substr((string) $t, 0, 5) : '?';
        return $fmt($s['start_time'] ?? null) . ' → ' . $fmt($s['end_time'] ?? null);
    }

    private function callShiftEndpoint(callable $fn): \Symfony\Component\HttpFoundation\Response|array
    {
        return $this->callPurchaseEndpoint($fn);
    }

    private function shiftPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-shift-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingShiftConfirmation($user): ?array
    {
        $pending = Cache::get('assist-shift-pending:' . $user->id . ':' . (int) session('current_company_id'));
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
