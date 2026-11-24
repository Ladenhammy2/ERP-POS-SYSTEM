<?php

namespace Modules\Assistant\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;
use App\Models\HRMbot\LeaveType;
use App\Models\HRMbot\LeaveBalance;

/**
 * Leave-type and leave-balance administration — replays the same
 * controller endpoints the Leave Types and Leave Balances pages call,
 * so validation, audit writes, tenant checks and the live-request
 * guards are identical.
 *
 * English-only output: paid/unpaid, carry-forward and balance numbers
 * are described in plain language — no field names or codes.
 */
trait LeaveAdminTools
{
    private const LEAVE_ADMIN_TOOLS = [
        // ── Reads ──────────────────────────────────────────────────────
        'get_leave_type' => [
            'description' => 'Detail one leave type — yearly entitlement, paid or unpaid, carry-forward, status, plus how many requests and balances exist on it.',
            'parameters' => [
                'leave_type' => ['type' => 'string', 'required' => true, 'description' => 'Leave type name or code'],
            ],
            'permission' => ['leave.view', 'leave.manage', 'leave.assign', 'leave.create', 'leave.edit'],
            'module' => 'HRM',
            'handler' => 't_get_leave_type',
        ],
        'leave_balance_list' => [
            'description' => 'Browse every employee\'s leave balances — allocated, used, pending and remaining days. Filter by employee, leave type, year, or free-text search. HR administration view.',
            'parameters' => [
                'employee' => ['type' => 'string', 'description' => 'Name or employee number'],
                'leave_type' => ['type' => 'string', 'description' => 'Leave type name or code'],
                'year' => ['type' => 'integer', 'description' => 'Balance year'],
                'search' => ['type' => 'string', 'description' => 'Free-text search'],
            ],
            'permission' => ['leave.assign', 'leave.view'],
            'module' => 'HRM',
            'handler' => 't_leave_balance_list',
        ],

        // ── Leave type writes ──────────────────────────────────────────
        'create_leave_type' => [
            'description' => 'Create a new leave type (e.g. "Annual leave") with a yearly entitlement, paid/unpaid flag and carry-forward rule. Creating one immediately allocates this year\'s balance to every active employee at the entitlement. Staff-only, requires confirmation.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true, 'description' => 'Display name, e.g. "Annual leave"'],
                'code' => ['type' => 'string', 'required' => true, 'description' => 'Short unique code, e.g. "AL"'],
                'default_days' => ['type' => 'number', 'description' => 'Yearly entitlement in days'],
                'paid' => ['type' => 'boolean', 'description' => 'Whether this leave is paid (default true)'],
                'carry_forward' => ['type' => 'boolean', 'description' => 'Whether leftover days roll into next year'],
                'description' => ['type' => 'string', 'description' => 'Optional explanation shown to staff'],
            ],
            'permission' => 'leave.create',
            'module' => 'HRM',
            'handler' => 't_create_leave_type',
        ],
        'update_leave_type' => [
            'description' => 'Update a leave type — rename, change the yearly entitlement, flip paid/unpaid, toggle carry-forward, or activate/deactivate. Requires confirmation.',
            'parameters' => [
                'leave_type' => ['type' => 'string', 'required' => true, 'description' => 'Leave type name or code'],
                'name' => ['type' => 'string'],
                'code' => ['type' => 'string'],
                'default_days' => ['type' => 'number'],
                'paid' => ['type' => 'boolean'],
                'carry_forward' => ['type' => 'boolean'],
                'description' => ['type' => 'string'],
                'status' => ['type' => 'string', 'description' => '"active" or "inactive"'],
            ],
            'permission' => 'leave.edit',
            'module' => 'HRM',
            'handler' => 't_update_leave_type',
        ],
        'delete_leave_type' => [
            'description' => 'Delete a leave type. Refuses when any leave request — even a trashed one — references it; set it inactive instead. Requires confirmation.',
            'parameters' => [
                'leave_type' => ['type' => 'string', 'required' => true, 'description' => 'Leave type name or code'],
            ],
            'permission' => 'leave.delete',
            'module' => 'HRM',
            'handler' => 't_delete_leave_type',
        ],

        // ── Balance writes ─────────────────────────────────────────────
        'allocate_leave_balance' => [
            'description' => 'Give an employee a leave balance for a type and year — e.g. 21 days of annual leave for 2026. Days default to the type\'s yearly entitlement; carried-forward days are worked out automatically when not given. Requires confirmation.',
            'parameters' => [
                'employee' => ['type' => 'string', 'required' => true, 'description' => 'Name or employee number'],
                'leave_type' => ['type' => 'string', 'required' => true, 'description' => 'Leave type name or code'],
                'year' => ['type' => 'integer', 'description' => 'Defaults to the current year'],
                'allocated_days' => ['type' => 'number', 'description' => 'Days to grant — defaults to the type\'s yearly entitlement'],
                'carried_forward_days' => ['type' => 'number', 'description' => 'Days rolled over — defaults to the automatic carry-forward calculation'],
            ],
            'permission' => 'leave.assign',
            'module' => 'HRM',
            'handler' => 't_allocate_leave_balance',
        ],
        'update_leave_balance' => [
            'description' => 'Change an existing leave balance\'s allocated or carried-forward days. The employee, leave type and year identify the balance — they can only be changed when no live requests rely on it. Requires confirmation.',
            'parameters' => [
                'employee' => ['type' => 'string', 'required' => true],
                'leave_type' => ['type' => 'string', 'required' => true],
                'year' => ['type' => 'integer', 'description' => 'Defaults to the current year'],
                'allocated_days' => ['type' => 'number'],
                'carried_forward_days' => ['type' => 'number'],
            ],
            'permission' => 'leave.assign',
            'module' => 'HRM',
            'handler' => 't_update_leave_balance',
        ],
        'remove_leave_balance' => [
            'description' => 'Remove an employee\'s leave balance for a type and year. Refuses while pending or approved requests rely on it. Requires confirmation.',
            'parameters' => [
                'employee' => ['type' => 'string', 'required' => true],
                'leave_type' => ['type' => 'string', 'required' => true],
                'year' => ['type' => 'integer', 'description' => 'Defaults to the current year'],
            ],
            'permission' => 'leave.assign',
            'module' => 'HRM',
            'handler' => 't_remove_leave_balance',
        ],
        'bulk_allocate_leave' => [
            'description' => 'Year-start allocation — grant every active employee a balance on every active leave type for a year, using each type\'s yearly entitlement. Existing balances are skipped, never overwritten. Requires confirmation.',
            'parameters' => [
                'year' => ['type' => 'integer', 'description' => 'Defaults to the current year'],
            ],
            'permission' => 'leave.assign',
            'module' => 'HRM',
            'handler' => 't_bulk_allocate_leave',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_get_leave_type(array $a, $user): array
    {
        $pick = $this->pickLeaveType((string) ($a['leave_type'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $type = $pick['type'];
        $res = $this->callLeaveAdminEndpoint(fn () => app(\App\Http\Controllers\HRMbot\LeaveTypeController::class)->show($type));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $requests = collect($d['leave_requests'] ?? []);
        $balances = collect($d['leave_balances'] ?? []);
        $holders = $balances->map(fn ($b) => trim(($b['employee']['first_name'] ?? '') . ' ' . ($b['employee']['last_name'] ?? '')))
            ->filter()->unique()->take(5)->values()->all();

        return [
            'summary' => "'{$d['name']}' ({$d['code']}) — {$this->leaveTypeFacts($d)}. "
                . $requests->count() . ' request(s) and ' . $balances->count() . ' balance(s) exist on it'
                . ($holders ? ' — held by ' . implode(', ', $holders) . (count($holders) < $balances->count() ? '…' : '') : '')
                . '.',
            'data' => [
                'name' => $d['name'],
                'code' => $d['code'],
                'yearly entitlement' => (float) ($d['default_days'] ?? 0) . ' days',
                'pay treatment' => ! empty($d['is_paid']) ? 'paid leave' : 'unpaid leave — deducts from net pay',
                'year-end rule' => ! empty($d['is_carry_forward']) ? 'leftover days carry into next year' : 'unused days lapse at year end',
                'status' => ($d['status'] ?? 'active') === 'active' ? 'active' : 'inactive',
                'requests on this type' => $requests->count(),
                'balances on this type' => $balances->count(),
                'description' => $d['description'] ?? null,
            ],
        ];
    }

    private function t_leave_balance_list(array $a, $user): array
    {
        $params = ['per_page' => $this->limit($a, 20), 'sort' => 'employee', 'dir' => 'asc'];
        if (($v = trim((string) ($a['search'] ?? ''))) !== '') {
            $params['search'] = $v;
        }
        if (($v = trim((string) ($a['employee'] ?? ''))) !== '') {
            $ep = $this->pickEmployee($v);
            if (isset($ep['error'])) {
                return $ep['error'];
            }
            $params['employee_id'] = $ep['employee']->id;
        }
        if (($v = trim((string) ($a['leave_type'] ?? ''))) !== '') {
            $lp = $this->pickLeaveType($v);
            if (isset($lp['error'])) {
                return $lp['error'];
            }
            $params['leave_type_id'] = $lp['type']->id;
        }
        if (! empty($a['year'])) {
            $params['year'] = (int) $a['year'];
        }

        $res = $this->callLeaveAdminEndpoint(fn () => app(\App\Http\Controllers\HRMbot\LeaveBalanceController::class)
            ->index(Request::create('/api/leave-balances', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($b) => $this->balanceRow($b))->all();
        $total = $page['total'] ?? count($rows);

        return [
            'summary' => "{$total} leave balance(s)" . ($total > count($rows) ? " — first {$this->limit($a, 20)} shown." : '.'),
            'table' => self::tbl(
                [
                    $this->col('employee', 'Employee'),
                    $this->col('type', 'Leave type'),
                    $this->col('year', 'Year', 'number'),
                    $this->col('allocated', 'Allocated', 'number'),
                    $this->col('carried', 'Carried fwd', 'number'),
                    $this->col('used', 'Used', 'number'),
                    $this->col('pending', 'Pending', 'number'),
                    $this->col('left', 'Available', 'number'),
                ],
                $rows
            ),
        ];
    }

    // =====================================================================
    // Leave type writes
    // =====================================================================

    private function leaveTypePayload(array $a, ?LeaveType $existing = null): array
    {
        $payload = $existing ? [
            'name' => $existing->name,
            'code' => $existing->code,
            'description' => $existing->description,
            'default_days' => (float) $existing->default_days,
            'is_paid' => (bool) $existing->is_paid,
            'is_carry_forward' => (bool) $existing->is_carry_forward,
            'status' => $existing->status,
        ] : [];
        $changed = [];

        if (array_key_exists('name', $a) && trim((string) $a['name']) !== '') {
            $payload['name'] = trim((string) $a['name']);
            $changed[] = 'name';
        }
        if (array_key_exists('code', $a) && trim((string) $a['code']) !== '') {
            $payload['code'] = strtoupper(trim((string) $a['code']));
            $changed[] = 'code';
        }
        if (array_key_exists('default_days', $a) && $a['default_days'] !== null && $a['default_days'] !== '') {
            $payload['default_days'] = (float) $a['default_days'];
            $changed[] = 'yearly entitlement';
        }
        if (array_key_exists('paid', $a) && $a['paid'] !== null) {
            $payload['is_paid'] = (bool) $a['paid'];
            $changed[] = 'pay treatment';
        }
        if (array_key_exists('carry_forward', $a) && $a['carry_forward'] !== null) {
            $payload['is_carry_forward'] = (bool) $a['carry_forward'];
            $changed[] = 'carry-forward';
        }
        if (array_key_exists('description', $a)) {
            $payload['description'] = $a['description'] === null ? null : (string) $a['description'];
            $changed[] = 'description';
        }
        if (array_key_exists('status', $a) && $a['status'] !== null) {
            $st = strtolower(trim((string) $a['status']));
            if (! in_array($st, ['active', 'inactive'], true)) {
                return [null, [], 'Status must be "active" or "inactive".'];
            }
            $payload['status'] = $st;
            $changed[] = 'status';
        }

        if (! $existing) {
            $payload += ['default_days' => 0, 'is_paid' => true, 'is_carry_forward' => false, 'status' => 'active'];
            $problems = [];
            if (empty($payload['name'])) {
                $problems[] = 'a name';
            }
            if (empty($payload['code'])) {
                $problems[] = 'a short code';
            }
            if ($problems) {
                return [null, [], 'To create a leave type I need ' . implode(' and ', $problems) . ' — e.g. name "Annual leave", code "AL".'];
            }
        }

        return [$payload, $changed, null];
    }

    private function leaveTypeFacts(array $d): string
    {
        return (float) ($d['default_days'] ?? 0) . ' days a year, '
            . (! empty($d['is_paid']) ? 'paid' : 'unpaid') . ', '
            . (! empty($d['is_carry_forward']) ? 'leftover days carry forward' : 'no carry-forward')
            . ', ' . (($d['status'] ?? 'active') === 'active' ? 'active' : 'inactive');
    }

    private function t_create_leave_type(array $a, $user): array
    {
        [$payload, , $err] = $this->leaveTypePayload($a);
        if ($err) {
            return ['summary' => $err];
        }
        $scope = 'leave-type-create:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_leave_type', $scope, $user)) {
            return [
                'summary' => "About to create leave type '{$payload['name']}' ({$payload['code']}) — {$this->leaveTypeFacts($payload)}. "
                    . 'Creating it immediately gives every active employee a ' . now()->year . " balance at that entitlement. "
                    . 'Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->leaveAdminPending($user, 'create_leave_type', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callLeaveAdminEndpoint(fn () => app(\App\Http\Controllers\HRMbot\LeaveTypeController::class)
            ->store(Request::create('/api/leave-types', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Leave type '{$payload['name']}' created — {$this->leaveTypeFacts($payload)}. "
            . 'Every active employee was automatically given a ' . now()->year . ' balance at the entitlement; adjust anyone with update_leave_balance or allocate other years with allocate_leave_balance.'];
    }

    private function t_update_leave_type(array $a, $user): array
    {
        $pick = $this->pickLeaveType((string) ($a['leave_type'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $type = $pick['type'];
        [$payload, $changed, $err] = $this->leaveTypePayload($a, $type);
        if ($err) {
            return ['summary' => $err];
        }
        if ($changed === []) {
            return ['summary' => 'Give me at least one change — name, code, yearly days, paid, carry-forward, description or status.'];
        }
        $paidFlip = array_key_exists('is_paid', $payload) && (bool) $type->is_paid !== (bool) $payload['is_paid'];
        $scope = "leave-type-upd:{$type->id}:" . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_leave_type', $scope, $user)) {
            return [
                'summary' => "About to update leave type '{$type->name}' — changing " . implode(', ', $changed)
                    . " → {$this->leaveTypeFacts($payload)}."
                    . ($paidFlip ? ' Flipping paid/unpaid re-syncs the draft payslips of everyone with approved requests of this type.' : '')
                    . ' Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->leaveAdminPending($user, 'update_leave_type', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callLeaveAdminEndpoint(fn () => app(\App\Http\Controllers\HRMbot\LeaveTypeController::class)
            ->update(Request::create("/api/leave-types/{$type->id}", 'PUT', $payload), $type));
        if (is_array($res)) {
            return $res;
        }
        $fresh = $type->fresh();
        return ['summary' => "Leave type '{$fresh->name}' updated — {$this->leaveTypeFacts($fresh->toArray())}."];
    }

    private function t_delete_leave_type(array $a, $user): array
    {
        $pick = $this->pickLeaveType((string) ($a['leave_type'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $type = $pick['type'];
        $requestCount = $type->leaveRequests()->withTrashed()->count();
        $scope = "leave-type-del:{$type->id}";
        if (! self::confirmTokenValid($a, 'delete_leave_type', $scope, $user)) {
            return [
                'summary' => "About to delete leave type '{$type->name}'"
                    . ($requestCount > 0
                        ? " — {$requestCount} request(s) reference it, so the delete will be refused; setting it inactive is the safer route."
                        : ' — no requests reference it, and any employee balances on it go with it.')
                    . ' Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->leaveAdminPending($user, 'delete_leave_type', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callLeaveAdminEndpoint(fn () => app(\App\Http\Controllers\HRMbot\LeaveTypeController::class)->destroy($type));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Leave type '{$type->name}' deleted."];
    }

    // =====================================================================
    // Balance writes
    // =====================================================================

    /** Resolve the (employee, type, year) triple → [employee, type, year, balance?, error?] */
    private function leaveBalanceTriple(array $a, bool $requireBalance = false): array
    {
        $ep = $this->pickEmployee((string) ($a['employee'] ?? ''));
        if (isset($ep['error'])) {
            return [null, null, null, null, $ep['error']];
        }
        $lp = $this->pickLeaveType((string) ($a['leave_type'] ?? ''));
        if (isset($lp['error'])) {
            return [null, null, null, null, $lp['error']];
        }
        $year = (int) ($a['year'] ?? now()->year);
        if ($year < 2000 || $year > 2100) {
            return [null, null, null, null, ['summary' => 'Give me a year between 2000 and 2100.']];
        }
        $balance = LeaveBalance::where('employee_id', $ep['employee']->id)
            ->where('leave_type_id', $lp['type']->id)
            ->where('year', $year)->first();
        if ($requireBalance && ! $balance) {
            return [null, null, null, null, ['summary' => "No {$year} balance exists for {$ep['employee']->first_name} {$ep['employee']->last_name} on {$lp['type']->name} — allocate one first."]];
        }
        return [$ep['employee'], $lp['type'], $year, $balance, null];
    }

    private function t_allocate_leave_balance(array $a, $user): array
    {
        [$emp, $type, $year, $existing, $err] = $this->leaveBalanceTriple($a);
        if ($err) {
            return $err;
        }
        if ($existing) {
            return ['summary' => "{$emp->first_name} {$emp->last_name} already has a {$year} balance on {$type->name} — use update_leave_balance to change its days."];
        }
        if ($type->status !== 'active') {
            return ['summary' => "Leave type '{$type->name}' is inactive — balances can't be allocated on it until it's reactivated."];
        }
        // The endpoint reads both keys unconditionally — send null so its
        // own defaults apply (type entitlement / automatic carry-forward).
        $payload = [
            'employee_id' => $emp->id,
            'leave_type_id' => $type->id,
            'year' => $year,
            'allocated_days' => null,
            'carried_forward_days' => null,
        ];
        $daysNote = 'the type\'s ' . (float) $type->default_days . '-day yearly entitlement';
        if (isset($a['allocated_days']) && $a['allocated_days'] !== '') {
            $payload['allocated_days'] = (float) $a['allocated_days'];
            $daysNote = (float) $a['allocated_days'] . ' days';
        }
        if (isset($a['carried_forward_days']) && $a['carried_forward_days'] !== '') {
            $payload['carried_forward_days'] = (float) $a['carried_forward_days'];
        }

        $scope = 'leave-bal-add:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'allocate_leave_balance', $scope, $user)) {
            return [
                'summary' => "About to give {$emp->first_name} {$emp->last_name} {$daysNote} of {$type->name} for {$year}"
                    . ($payload['carried_forward_days'] === null ? ' — carried-forward days get worked out automatically' : '')
                    . '. Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->leaveAdminPending($user, 'allocate_leave_balance', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callLeaveAdminEndpoint(fn () => app(\App\Http\Controllers\HRMbot\LeaveBalanceController::class)
            ->store(Request::create('/api/leave-balances', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $b = LeaveBalance::where('employee_id', $emp->id)->where('leave_type_id', $type->id)->where('year', $year)->first();
        return ['summary' => "{$emp->first_name} {$emp->last_name} now has a {$year} {$type->name} balance — "
            . $this->balanceWords($b) . '.'];
    }

    private function t_update_leave_balance(array $a, $user): array
    {
        [$emp, $type, $year, $balance, $err] = $this->leaveBalanceTriple($a, requireBalance: true);
        if ($err) {
            return $err;
        }
        // The endpoint defaults missing day keys destructively (allocated
        // → the type's entitlement, carried → 0) — carry the balance's
        // current values for anything the user isn't changing, exactly
        // like the form does.
        $payload = [
            'employee_id' => $emp->id,
            'leave_type_id' => $type->id,
            'year' => $year,
            'allocated_days' => (float) $balance->allocated_days,
            'carried_forward_days' => (float) $balance->carried_forward_days,
        ];
        $changed = [];
        if (isset($a['allocated_days']) && $a['allocated_days'] !== '') {
            $payload['allocated_days'] = (float) $a['allocated_days'];
            $changed[] = 'allocated days → ' . (float) $a['allocated_days'];
        }
        if (isset($a['carried_forward_days']) && $a['carried_forward_days'] !== '') {
            $payload['carried_forward_days'] = (float) $a['carried_forward_days'];
            $changed[] = 'carried-forward days → ' . (float) $a['carried_forward_days'];
        }
        if ($changed === []) {
            return ['summary' => 'Give me the new allocated days and/or carried-forward days. The employee, type and year stay put — a re-point needs a fresh allocation.'];
        }

        $scope = "leave-bal-upd:{$balance->id}:" . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_leave_balance', $scope, $user)) {
            return [
                'summary' => "About to update {$emp->first_name} {$emp->last_name}'s {$year} {$type->name} balance — "
                    . implode(', ', $changed) . " (currently {$this->balanceWords($balance)}). "
                    . 'Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->leaveAdminPending($user, 'update_leave_balance', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callLeaveAdminEndpoint(fn () => app(\App\Http\Controllers\HRMbot\LeaveBalanceController::class)
            ->update(Request::create("/api/leave-balances/{$balance->id}", 'PUT', $payload), $balance));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Balance updated — {$emp->first_name} {$emp->last_name}'s {$year} {$type->name} is now {$this->balanceWords($balance->fresh())}."];
    }

    private function t_remove_leave_balance(array $a, $user): array
    {
        [$emp, $type, $year, $balance, $err] = $this->leaveBalanceTriple($a, requireBalance: true);
        if ($err) {
            return $err;
        }
        $live = \App\Models\HRMbot\LeaveRequest::where('employee_id', $balance->employee_id)
            ->where('leave_type_id', $balance->leave_type_id)
            ->whereIn('status', ['pending', 'approved'])
            ->whereYear('start_date', $balance->year)->count();
        $scope = "leave-bal-del:{$balance->id}";
        if (! self::confirmTokenValid($a, 'remove_leave_balance', $scope, $user)) {
            return [
                'summary' => "About to remove {$emp->first_name} {$emp->last_name}'s {$year} {$type->name} balance ({$this->balanceWords($balance)})"
                    . ($live > 0 ? " — {$live} pending or approved request(s) rely on it, so the removal will be refused." : '.')
                    . ' Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->leaveAdminPending($user, 'remove_leave_balance', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callLeaveAdminEndpoint(fn () => app(\App\Http\Controllers\HRMbot\LeaveBalanceController::class)->destroy($balance));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Removed {$emp->first_name} {$emp->last_name}'s {$year} {$type->name} balance."];
    }

    private function t_bulk_allocate_leave(array $a, $user): array
    {
        $year = (int) ($a['year'] ?? now()->year);
        if ($year < 2000 || $year > 2100) {
            return ['summary' => 'Give me a year between 2000 and 2100.'];
        }
        $activeTypes = LeaveType::where('status', 'active')->count();
        $activeEmployees = \App\Models\HRMbot\Employee::where('status', 'active')->count();
        if ($activeTypes === 0) {
            return ['summary' => 'There are no active leave types — create one first.'];
        }
        if ($activeEmployees === 0) {
            return ['summary' => 'There are no active employees to allocate to.'];
        }

        $scope = "leave-bulk:{$year}";
        if (! self::confirmTokenValid($a, 'bulk_allocate_leave', $scope, $user)) {
            return [
                'summary' => "About to allocate {$year} leave balances — every active employee ({$activeEmployees}) gets a balance on every active leave type ({$activeTypes}) at each type's yearly entitlement. Existing balances are skipped, never overwritten. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->leaveAdminPending($user, 'bulk_allocate_leave', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callLeaveAdminEndpoint(fn () => app(\App\Http\Controllers\HRMbot\LeaveBalanceController::class)
            ->bulkAllocate(Request::create('/api/leave-balances/bulk-allocate', 'POST', ['year' => $year])));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true);
        return ['summary' => "Year-start allocation for {$year} done — " . (int) ($d['created'] ?? 0) . ' balance(s) created, '
            . (int) ($d['skipped'] ?? 0) . ' already existed and were left untouched.'];
    }

    // =====================================================================
    // Formatting + plumbing
    // =====================================================================

    /** "14 allocated, 3 used, 2 carried forward, 13 left (1 pending)" */
    private function balanceWords(?LeaveBalance $b): string
    {
        if (! $b) {
            return 'no balance';
        }
        $out = (float) $b->allocated_days . ' allocated';
        if ((float) $b->carried_forward_days > 0) {
            $out .= ' + ' . (float) $b->carried_forward_days . ' carried forward';
        }
        $out .= ', ' . (float) $b->used_days . ' used, ' . (float) $b->remaining_days . ' left';
        if ((float) $b->pending_days > 0) {
            $out .= ' (' . (float) $b->pending_days . ' day(s) held by pending requests)';
        }
        return $out;
    }

    private function balanceRow(array $b): array
    {
        $emp = $b['employee'] ?? [];
        $lt = $b['leave_type'] ?? $b['leaveType'] ?? [];
        return [
            'employee' => trim(($emp['first_name'] ?? '') . ' ' . ($emp['last_name'] ?? '')) ?: '—',
            'type' => $lt['name'] ?? '—',
            'year' => (int) ($b['year'] ?? 0),
            'allocated' => (float) ($b['allocated_days'] ?? 0),
            'carried' => (float) ($b['carried_forward_days'] ?? 0),
            'used' => (float) ($b['used_days'] ?? 0),
            'pending' => (float) ($b['pending_days'] ?? 0),
            'left' => (float) ($b['available_days'] ?? (($b['allocated_days'] ?? 0) + ($b['carried_forward_days'] ?? 0) - ($b['used_days'] ?? 0))),
        ];
    }

    private function callLeaveAdminEndpoint(callable $fn): \Symfony\Component\HttpFoundation\Response|array
    {
        return $this->callPurchaseEndpoint($fn);
    }

    private function leaveAdminPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-leave-admin-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingLeaveAdminConfirmation($user): ?array
    {
        $pending = Cache::get('assist-leave-admin-pending:' . $user->id . ':' . (int) session('current_company_id'));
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
