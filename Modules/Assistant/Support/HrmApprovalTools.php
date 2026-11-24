<?php

namespace Modules\Assistant\Support;

use App\Http\Controllers\HRMbot\AdvanceSalaryRequestController;
use App\Http\Controllers\HRMbot\AttendanceExceptionController;
use App\Http\Controllers\HRMbot\AttendanceTimesheetController;
use App\Http\Controllers\HRMbot\DocumentAuditLogController;
use App\Http\Controllers\HRMbot\DocumentController;
use App\Http\Controllers\HRMbot\LeaveRequestController;
use App\Models\HRMbot\AdvanceSalaryRequest;
use App\Models\HRMbot\AttendanceException;
use App\Models\HRMbot\AttendanceTimesheet;
use App\Models\HRMbot\EmployeeDocument;
use App\Models\HRMbot\LeaveRequest;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The maker-checker half of HRM — every approve/reject/decision workflow the
 * admin pages expose. All writes preview first and replay the real page
 * controllers, so the server-side segregation-of-duties guards (you can never
 * decide your own request), status rules, validation and audit writes apply
 * exactly as the UI enforces them.
 */
trait HrmApprovalTools
{
    private const HRM_APPROVAL_TOOLS = [
        'pending_leave_approvals' => [
            'description' => 'The approver\'s leave queue — every PENDING leave request waiting for a decision, with employee, type, dates, days and how long it has waited. Use before review_leave_request to find what needs deciding. Requires leave.approve.',
            'parameters' => [
                'employee' => ['type' => 'string', 'description' => 'Narrow to one employee'],
            ],
            'permission' => 'leave.approve',
            'module' => 'HRM',
            'handler' => 't_pending_leave_approvals',
        ],
        'review_leave_request' => [
            'description' => 'Decide a PENDING leave request — the Leave page\'s Approve/Reject buttons. decision approve|reject required (reject needs a reason); identify the request by its id, or by employee + start_date when they have exactly one pending. Approving deducts the days from the year balance; rejecting frees the reserved days. You can never decide your own request — the server refuses it. First call previews the decision and issues a confirm_token — nothing is decided until the token comes back. Requires leave.approve.',
            'parameters' => [
                'decision' => ['type' => 'string', 'required' => true, 'description' => 'approve | reject'],
                'request' => ['type' => 'string', 'description' => 'Request id — the surest way'],
                'employee' => ['type' => 'string', 'description' => 'Employee name/number — used when request id is unknown'],
                'start_date' => ['type' => 'string', 'description' => 'Y-m-d — picks between several pending requests'],
                'reason' => ['type' => 'string', 'description' => 'Required for reject — shown to the employee'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'leave.approve',
            'module' => 'HRM',
            'handler' => 't_review_leave_request',
        ],
        'review_advance_request' => [
            'description' => 'Decide a pending or stalled advance-salary request — the Advances page\'s Approve/Reject/Stall actions. decision approve|reject|stall required; reject needs remarks (they go to the employee). Approve schedules the installments against covering payroll periods. You can never decide your own request. Identify by request id or employee (+month). First call previews and issues a confirm_token. Requires advance_salary.approve.',
            'parameters' => [
                'decision' => ['type' => 'string', 'required' => true, 'description' => 'approve | reject | stall'],
                'request' => ['type' => 'string', 'description' => 'Request id'],
                'employee' => ['type' => 'string', 'description' => 'Employee name/number'],
                'month' => ['type' => 'string', 'description' => 'Y-m — picks between several open requests'],
                'remarks' => ['type' => 'string', 'description' => 'Required for reject; optional note on approve/stall'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'advance_salary.approve',
            'module' => 'HRM',
            'handler' => 't_review_advance_request',
        ],
        'pending_document_reviews' => [
            'description' => 'The HR document library — every employee document with its owner, type, status (pending_review | approved | rejected | changes_requested | withdrawn | expired), current version and expiry. Defaults to the review queue (pending_review + changes_requested). Filters: search (employee name/number, type, status), employee, document_type, status, expiry (expiring|expired). Requires document.view.',
            'parameters' => [
                'search' => ['type' => 'string'],
                'employee' => ['type' => 'string', 'description' => 'Employee name/number'],
                'document_type' => ['type' => 'string', 'description' => 'Document type name'],
                'status' => ['type' => 'string', 'description' => 'pending_review (default) | approved | rejected | changes_requested | withdrawn | expired | all'],
                'expiry' => ['type' => 'string', 'description' => 'expiring | expired'],
                'limit' => ['type' => 'integer'],
            ],
            'permission' => 'document.view',
            'module' => 'HRM',
            'handler' => 't_pending_document_reviews',
        ],
        'review_employee_document' => [
            'description' => 'Review an employee document — the Documents page\'s Approve / Reject / Request-changes actions on the pending version. decision approve|reject|request_changes required; reject and request_changes need a reason (shown to the employee). You can never review a document you uploaded yourself. Identify by document id, or employee + document type name. First call previews and issues a confirm_token. Approve needs document.approve; reject and request_changes need document.reject.',
            'parameters' => [
                'decision' => ['type' => 'string', 'required' => true, 'description' => 'approve | reject | request_changes'],
                'document' => ['type' => 'string', 'description' => 'Document id'],
                'employee' => ['type' => 'string', 'description' => 'Employee name/number'],
                'document_type' => ['type' => 'string', 'description' => 'Type name — picks the document when using employee'],
                'reason' => ['type' => 'string', 'description' => 'Required for reject and request_changes'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => ['document.approve', 'document.reject'],
            'module' => 'HRM',
            'handler' => 't_review_employee_document',
        ],
        'resolve_attendance_exception' => [
            'description' => 'Close an OPEN attendance exception — the Exceptions page\'s Resolve / Ignore actions. action resolve|ignore required (resolve = fixed by a correction or manual check; ignore = reviewed and dismissed); optional notes are recorded on the row. Identify by exception id, or employee + date. First call previews and issues a confirm_token. Requires attendance.exception.resolve.',
            'parameters' => [
                'action' => ['type' => 'string', 'required' => true, 'description' => 'resolve | ignore'],
                'exception' => ['type' => 'string', 'description' => 'Exception id'],
                'employee' => ['type' => 'string', 'description' => 'Employee name/number'],
                'date' => ['type' => 'string', 'description' => 'Y-m-d — the flagged day'],
                'notes' => ['type' => 'string', 'description' => 'What fixed it / why ignored'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'attendance.exception.resolve',
            'module' => 'HRM',
            'handler' => 't_resolve_attendance_exception',
        ],
        'generate_timesheets' => [
            'description' => 'Generate attendance timesheets for a date range — the Timesheets page\'s Generate button. from_date + to_date (Y-m-d) required; optional employee limits it to one person, otherwise every active employee is aggregated. Re-running refreshes unlocked timesheets. First call previews how many timesheets will be generated and issues a confirm_token. Requires attendance.timesheet.generate.',
            'parameters' => [
                'from_date' => ['type' => 'string', 'required' => true, 'description' => 'Y-m-d'],
                'to_date' => ['type' => 'string', 'required' => true, 'description' => 'Y-m-d'],
                'employee' => ['type' => 'string', 'description' => 'Employee name/number — omit for all active staff'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'attendance.timesheet.generate',
            'module' => 'HRM',
            'handler' => 't_generate_timesheets',
        ],
        'timesheet_lock' => [
            'description' => 'Lock or unlock an employee\'s timesheet — the Timesheets page\'s lock action. action lock|unlock required. Locking freezes the totals so payroll runs against fixed numbers; unlocking reopens it. Identify by employee + the period (from_date/to_date) or say period="latest". First call previews and issues a confirm_token. Requires attendance.timesheet.lock.',
            'parameters' => [
                'action' => ['type' => 'string', 'required' => true, 'description' => 'lock | unlock'],
                'employee' => ['type' => 'string', 'required' => true, 'description' => 'Employee name/number'],
                'from_date' => ['type' => 'string', 'description' => 'Y-m-d period start — or use period'],
                'to_date' => ['type' => 'string', 'description' => 'Y-m-d period end'],
                'period' => ['type' => 'string', 'description' => '"latest" (default) — the employee\'s newest timesheet'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'attendance.timesheet.lock',
            'module' => 'HRM',
            'handler' => 't_timesheet_lock',
        ],
        'document_audit_log' => [
            'description' => 'The per-document audit feed — who uploaded, approved, rejected, requested changes, superseded or downloaded which document and when. Filters: document (id), user, action, from/to dates. Requires document.audit.',
            'parameters' => [
                'document' => ['type' => 'string', 'description' => 'Employee-document id'],
                'user' => ['type' => 'string', 'description' => 'Actor name'],
                'action' => ['type' => 'string', 'description' => 'uploaded | approved | rejected | changes_requested | superseded | downloaded | …'],
                'from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'limit' => ['type' => 'integer'],
            ],
            'permission' => 'document.audit',
            'module' => 'HRM',
            'handler' => 't_document_audit_log',
        ],
        'get_hrm_approvals_guide' => [
            'description' => 'Guide to the HRM approval workflows — leave, advance salary, documents, attendance exceptions, timesheets: the maker-checker rules, what each decision does, and what stays on the pages.',
            'parameters' => [],
            'module' => 'HRM',
            'handler' => 't_get_hrm_approvals_guide',
        ],
    ];

    // ==================================================================
    // Leave approvals
    // ==================================================================

    private function t_pending_leave_approvals(array $a, $user): array
    {
        $q = LeaveRequest::with(['employee.department', 'leaveType'])->where('status', 'pending')
            ->orderBy('start_date');
        if (trim((string) ($a['employee'] ?? '')) !== '') {
            $ep = $this->pickEmployee((string) $a['employee']);
            if (isset($ep['error'])) {
                return $ep['error'];
            }
            $q->where('employee_id', $ep['employee']->id);
        }
        $rows = $q->limit($this->limit($a, 30))->get();
        if ($rows->isEmpty()) {
            return ['summary' => 'No leave requests waiting for approval.'];
        }
        return [
            'summary' => $rows->count() . ' leave request(s) waiting for a decision.',
            'table' => self::tbl(
                [$this->col('id', 'Request'), $this->col('employee', 'Employee'), $this->col('type', 'Type'), $this->col('dates', 'Dates'), $this->col('days', 'Days', 'number'), $this->col('waiting', 'Waiting')],
                $rows->map(fn ($r) => [
                    'id' => $r->id,
                    'employee' => $r->employee?->name . ' (' . ($r->employee?->employee_number ?? '?') . ')',
                    'type' => $r->leaveType?->name,
                    'dates' => $r->start_date?->toDateString() . ' → ' . $r->end_date?->toDateString(),
                    'days' => (float) $r->total_days,
                    'waiting' => $r->created_at?->diffForHumans() ?? '—',
                ])->all()
            ),
            'data' => ['hint' => 'Decide with review_leave_request — the request id is in the first column.'],
        ];
    }

    private function t_review_leave_request(array $a, $user): array
    {
        $decision = strtolower(trim((string) ($a['decision'] ?? '')));
        if (! in_array($decision, ['approve', 'reject'], true)) {
            return ['summary' => 'Decision must be approve or reject.'];
        }
        $reason = trim((string) ($a['reason'] ?? ''));
        if ($decision === 'reject' && $reason === '') {
            return ['summary' => 'A rejection needs a reason — it is shown to the employee.'];
        }

        [$req, $err] = $this->pickPendingLeaveRequest($a);
        if (! $req) {
            return ['summary' => $err];
        }
        $who = $req->employee?->name ?? 'the employee';
        $span = $req->start_date?->toDateString() . ' → ' . $req->end_date?->toDateString();

        // Same SoD the controller enforces — refuse before a token mints.
        if ($req->employee?->user_id && (int) $req->employee->user_id === (int) $user->id) {
            return ['summary' => "This is your own leave request — another approver has to decide it."];
        }

        $scope = "leave-rev:{$req->id}:{$decision}";
        if (! self::confirmTokenValid($a, 'review_leave_request', $scope, $user)) {
            $effect = $decision === 'approve'
                ? "{$req->total_days} day(s) will be deducted from the " . $req->start_date?->year . ' balance'
                : 'the reserved days are released; the employee sees your reason';
            return [
                'summary' => "About to {$decision} {$who}'s {$req->leaveType?->name} request ({$span}, {$req->total_days} day(s)) — {$effect}. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => ['confirm_token' => self::issueConfirmToken('review_leave_request', $scope, $user), 'expires_minutes' => 10],
            ];
        }

        $req = LeaveRequest::with(['employee', 'leaveType'])->find($req->id);
        if (! $req || $req->status !== 'pending') {
            return ['summary' => 'That request was already decided — check pending_leave_approvals for the current queue.'];
        }
        try {
            $ctrl = app(LeaveRequestController::class);
            $res = $decision === 'approve'
                ? $ctrl->approve(Request::create('/api/leave-requests/x/approve', 'POST', []), $req)
                : $ctrl->reject(Request::create('/api/leave-requests/x/reject', 'POST', ['rejection_reason' => $reason]), $req);
        } catch (ValidationException $e) {
            return ['summary' => 'Not ' . $decision . 'd: ' . collect($e->errors())->flatten()->first()];
        } catch (HttpException $e) {
            return ['summary' => $e->getMessage() ?: 'Not allowed.'];
        }
        $body = $res->getData(true);
        if ($res->getStatusCode() >= 400) {
            return ['summary' => $body['message'] ?? 'The decision was not recorded.'];
        }
        return ['summary' => ($body['message'] ?? 'Done.') . " ({$who}, {$span})"];
    }

    /** Pending request by id, or by employee (+optional start_date). */
    private function pickPendingLeaveRequest(array $a): array
    {
        $ref = trim((string) ($a['request'] ?? ''));
        $q = LeaveRequest::with(['employee', 'leaveType'])->where('status', 'pending');
        if ($ref !== '') {
            $req = is_numeric($ref) ? (clone $q)->find((int) $ref) : null;
            if (! $req) {
                return [null, LeaveRequest::where('status', '!=', 'pending')->find((int) $ref)
                    ? "Request #{$ref} is not pending — it was already decided."
                    : "No pending leave request with id {$ref}."];
            }
            return [$req, null];
        }
        $empRef = trim((string) ($a['employee'] ?? ''));
        if ($empRef === '') {
            return [null, 'Give me the request id or the employee — e.g. request="12" or employee="EMP-0004".'];
        }
        $ep = $this->pickEmployee($empRef);
        if (isset($ep['error'])) {
            return [null, $ep['error']['summary'] ?? 'No employee matched.'];
        }
        $q->where('employee_id', $ep['employee']->id);
        $date = trim((string) ($a['start_date'] ?? ''));
        if ($date !== '') {
            $q->whereDate('start_date', $date);
        }
        $rows = $q->orderBy('start_date')->get();
        if ($rows->isEmpty()) {
            return [null, "No pending leave request for {$ep['employee']->name}" . ($date !== '' ? " starting {$date}" : '') . '.'];
        }
        if ($rows->count() > 1) {
            $list = $rows->map(fn ($r) => "#{$r->id} ({$r->start_date?->toDateString()} → {$r->end_date?->toDateString()})")->implode(', ');
            return [null, "{$ep['employee']->name} has {$rows->count()} pending requests — give me the id of the one to decide: {$list}."];
        }
        return [$rows->first(), null];
    }

    // ==================================================================
    // Advance-salary approvals
    // ==================================================================

    private function t_review_advance_request(array $a, $user): array
    {
        $decision = strtolower(trim((string) ($a['decision'] ?? '')));
        if (! in_array($decision, ['approve', 'reject', 'stall'], true)) {
            return ['summary' => 'Decision must be approve, reject or stall.'];
        }
        $remarks = trim((string) ($a['remarks'] ?? $a['reason'] ?? ''));
        if ($decision === 'reject' && $remarks === '') {
            return ['summary' => 'A rejection needs remarks — they are shown to the employee.'];
        }

        [$req, $err] = $this->pickOpenAdvanceRequest($a);
        if (! $req) {
            return ['summary' => $err];
        }
        $who = $req->employee?->name ?? 'the employee';
        $what = "{$req->amount} {$req->currency_code} for {$req->requested_month}";

        if ($req->employee?->user_id && (int) $req->employee->user_id === (int) $user->id) {
            return ['summary' => 'This is your own advance request — another approver has to decide it.'];
        }

        $scope = "adv-rev:{$req->id}:{$decision}";
        if (! self::confirmTokenValid($a, 'review_advance_request', $scope, $user)) {
            $effect = match ($decision) {
                'approve' => 'the installments are scheduled against covering payroll periods',
                'reject' => 'the request is closed and the employee sees your remarks',
                'stall' => 'it is parked — it can still be decided later',
            };
            return [
                'summary' => "About to {$decision} {$who}'s advance request ({$what}, {$req->installments} installment(s)) — {$effect}. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => ['confirm_token' => self::issueConfirmToken('review_advance_request', $scope, $user), 'expires_minutes' => 10],
            ];
        }

        $req = AdvanceSalaryRequest::with('employee')->find($req->id);
        if (! $req || ! in_array($req->status, ['pending', 'stalled'], true)) {
            return ['summary' => 'That request is no longer open — it was already decided.'];
        }
        try {
            $reqHttp = Request::create('/x', 'POST', ['admin_remarks' => $remarks]);
            $res = app(AdvanceSalaryRequestController::class)->{$decision}($reqHttp, $req);
        } catch (ValidationException $e) {
            return ['summary' => 'Not ' . $decision . 'd: ' . collect($e->errors())->flatten()->first()];
        } catch (HttpException $e) {
            return ['summary' => $e->getMessage() ?: 'Not allowed.'];
        }
        $body = $res->getData(true);
        if ($res->getStatusCode() >= 400) {
            return ['summary' => $body['message'] ?? 'The decision was not recorded.'];
        }
        return ['summary' => ($body['message'] ?? 'Done.') . " ({$who}, {$what})"];
    }

    /** Open (pending/stalled) advance request by id, or employee (+month). */
    private function pickOpenAdvanceRequest(array $a): array
    {
        $ref = trim((string) ($a['request'] ?? ''));
        if ($ref !== '') {
            $req = is_numeric($ref) ? AdvanceSalaryRequest::with('employee')->find((int) $ref) : null;
            if (! $req) {
                return [null, "No advance request with id {$ref}."];
            }
            if (! in_array($req->status, ['pending', 'stalled'], true)) {
                return [null, 'Request #{$ref} is ' . self::hrmWords($req->status) . ' — only pending or stalled requests can be decided.'];
            }
            return [$req, null];
        }
        $empRef = trim((string) ($a['employee'] ?? ''));
        if ($empRef === '') {
            return [null, 'Give me the request id or the employee — e.g. request="7" or employee="EMP-0004".'];
        }
        $ep = $this->pickEmployee($empRef);
        if (isset($ep['error'])) {
            return [null, $ep['error']['summary'] ?? 'No employee matched.'];
        }
        $q = AdvanceSalaryRequest::with('employee')->where('employee_id', $ep['employee']->id)
            ->whereIn('status', ['pending', 'stalled'])->orderByDesc('id');
        $month = trim((string) ($a['month'] ?? ''));
        if ($month !== '') {
            $q->where('requested_month', $month);
        }
        $rows = $q->get();
        if ($rows->isEmpty()) {
            return [null, "No open advance request for {$ep['employee']->name}" . ($month !== '' ? " in {$month}" : '') . '.'];
        }
        if ($rows->count() > 1) {
            $list = $rows->map(fn ($r) => "#{$r->id} ({$r->amount} {$r->currency_code}, {$r->requested_month}, {$r->status})")->implode(', ');
            return [null, "{$ep['employee']->name} has {$rows->count()} open requests — give me the id: {$list}."];
        }
        return [$rows->first(), null];
    }

    // ==================================================================
    // Document review
    // ==================================================================

    private function t_pending_document_reviews(array $a, $user): array
    {
        $params = [];
        foreach (['search', 'status', 'expiry'] as $k) {
            if (trim((string) ($a[$k] ?? '')) !== '') {
                $params[$k] = trim((string) $a[$k]);
            }
        }
        if (($params['status'] ?? '') === 'all') {
            unset($params['status']);
        }
        if (! isset($params['status']) && ! isset($params['search'])) {
            $params['status'] = 'pending_review';
        }
        if (trim((string) ($a['employee'] ?? '')) !== '') {
            $ep = $this->pickEmployee((string) $a['employee']);
            if (isset($ep['error'])) {
                return $ep['error'];
            }
            $params['employee_id'] = $ep['employee']->id;
        }
        if (trim((string) ($a['document_type'] ?? '')) !== '') {
            $dt = \App\Models\HRMbot\DocumentType::whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $a['document_type']))])
                ->orWhere('name', 'like', '%' . trim((string) $a['document_type']) . '%')->first();
            if (! $dt) {
                return ['summary' => "No document type matching '{$a['document_type']}'."];
            }
            $params['document_type_id'] = $dt->id;
        }
        $params['per_page'] = $this->limit($a, 25);

        $res = app(DocumentController::class)->index(Request::create('/api/documents', 'GET', $params));
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? $body ?? []);
        if ($rows->isEmpty()) {
            return ['summary' => 'No employee documents match — ' . (($params['status'] ?? null) === 'pending_review' ? 'the review queue is empty.' : 'try widening the filters.')];
        }
        return [
            'summary' => $rows->count() . ' employee document(s)' . (($params['status'] ?? null) === 'pending_review' ? ' waiting for review.' : '.'),
            'table' => self::tbl(
                [$this->col('id', 'Doc'), $this->col('employee', 'Employee'), $this->col('type', 'Type'), $this->col('status', 'Status'), $this->col('version', 'Version'), $this->col('expiry', 'Expiry')],
                $rows->map(fn ($d) => [
                    'id' => $d['id'] ?? '—',
                    'employee' => trim(($d['employee']['first_name'] ?? '') . ' ' . ($d['employee']['last_name'] ?? '')) ?: '—',
                    'type' => $d['document_type']['name'] ?? $d['type_name'] ?? '—',
                    'status' => self::hrmWords($d['status'] ?? null),
                    'version' => isset($d['current_version']['version_number']) ? 'v' . $d['current_version']['version_number'] : '—',
                    'expiry' => $d['current_version']['expiry_date'] ?? '—',
                ])->all()
            ),
            'data' => ['hint' => 'Review with review_employee_document — the document id is in the first column.'],
        ];
    }

    private function t_review_employee_document(array $a, $user): array
    {
        $decision = strtolower(trim((string) ($a['decision'] ?? '')));
        if (! in_array($decision, ['approve', 'reject', 'request_changes'], true)) {
            return ['summary' => 'Decision must be approve, reject or request_changes.'];
        }
        $reason = trim((string) ($a['reason'] ?? ''));
        if (in_array($decision, ['reject', 'request_changes'], true) && $reason === '') {
            return ['summary' => "A {$decision} decision needs a reason — it is shown to the employee."];
        }
        // Route parity: approve -> document.approve; reject/request-changes -> document.reject.
        $need = $decision === 'approve' ? 'document.approve' : 'document.reject';
        if (! $user->hasPermission($need)) {
            return ['summary' => "You need the {$need} permission to {$decision} a document."];
        }

        [$doc, $err] = $this->pickReviewableDocument($a);
        if (! $doc) {
            return ['summary' => $err];
        }
        $who = $doc->employee?->name ?? 'the employee';
        $typeName = $doc->documentType?->name ?? 'document';

        $scope = "doc-rev:{$doc->id}:{$decision}";
        if (! self::confirmTokenValid($a, 'review_employee_document', $scope, $user)) {
            $effect = match ($decision) {
                'approve' => 'the pending version becomes the approved current version (any previous one is superseded)',
                'reject' => 'the document is closed as rejected — the employee sees your reason',
                'request_changes' => 'it goes back to the employee with your change notes',
            };
            return [
                'summary' => "About to {$decision} {$who}'s {$typeName} — {$effect}. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => ['confirm_token' => self::issueConfirmToken('review_employee_document', $scope, $user), 'expires_minutes' => 10],
            ];
        }

        try {
            $ctrl = app(DocumentController::class);
            $res = match ($decision) {
                'approve' => $ctrl->approve(Request::create('/x', 'POST', []), $doc->id),
                'reject' => $ctrl->reject(Request::create('/x', 'POST', ['reason' => $reason]), $doc->id),
                'request_changes' => $ctrl->requestChanges(Request::create('/x', 'POST', ['reason' => $reason]), $doc->id),
            };
        } catch (ValidationException $e) {
            return ['summary' => 'Not done: ' . collect($e->errors())->flatten()->first()];
        } catch (HttpException $e) {
            return ['summary' => $e->getMessage() ?: 'Not allowed.'];
        }
        $body = $res->getData(true);
        if ($res->getStatusCode() >= 400) {
            return ['summary' => $body['message'] ?? 'The review was not recorded.'];
        }
        return ['summary' => ($body['message'] ?? 'Done.') . " ({$who}'s {$typeName})"];
    }

    /** Reviewable document by id, or employee + type name. */
    private function pickReviewableDocument(array $a): array
    {
        $ref = trim((string) ($a['document'] ?? ''));
        if ($ref !== '') {
            $doc = is_numeric($ref) ? EmployeeDocument::with(['employee', 'documentType'])->find((int) $ref) : null;
            if (! $doc) {
                return [null, "No employee document with id {$ref}."];
            }
            if (! in_array($doc->status, ['pending_review', 'rejected', 'changes_requested'], true)) {
                return [null, 'Document #{$ref} is ' . self::hrmWords($doc->status) . ' — only pending, rejected or changes-requested documents can be reviewed.'];
            }
            return [$doc, null];
        }
        $empRef = trim((string) ($a['employee'] ?? ''));
        $typeRef = trim((string) ($a['document_type'] ?? ''));
        if ($empRef === '' || $typeRef === '') {
            return [null, 'Give me the document id, or the employee + document type — e.g. document="31" or employee="EMP-0004" + document_type="National ID".'];
        }
        $ep = $this->pickEmployee($empRef);
        if (isset($ep['error'])) {
            return [null, $ep['error']['summary'] ?? 'No employee matched.'];
        }
        $dt = \App\Models\HRMbot\DocumentType::whereRaw('LOWER(name) = ?', [mb_strtolower($typeRef)])
            ->orWhere('name', 'like', "%{$typeRef}%")->first();
        if (! $dt) {
            return [null, "No document type matching '{$typeRef}'."];
        }
        $rows = EmployeeDocument::with(['employee', 'documentType'])
            ->where('employee_id', $ep['employee']->id)->where('document_type_id', $dt->id)
            ->whereIn('status', ['pending_review', 'rejected', 'changes_requested'])->get();
        if ($rows->isEmpty()) {
            return [null, "{$ep['employee']->name} has no {$dt->name} awaiting review."];
        }
        if ($rows->count() > 1) {
            return [null, "{$ep['employee']->name} has {$rows->count()} {$dt->name} documents to review — give me the id: " . $rows->pluck('id')->implode(', ') . '.'];
        }
        return [$rows->first(), null];
    }

    // ==================================================================
    // Attendance exceptions & timesheets
    // ==================================================================

    private function t_resolve_attendance_exception(array $a, $user): array
    {
        $action = strtolower(trim((string) ($a['action'] ?? '')));
        if (! in_array($action, ['resolve', 'ignore'], true)) {
            return ['summary' => 'Action must be resolve or ignore.'];
        }
        [$ex, $err] = $this->pickOpenException($a);
        if (! $ex) {
            return ['summary' => $err];
        }
        $who = $ex->employee?->name ?? 'the employee';
        $what = str_replace('_', ' ', strtolower((string) $ex->exception_type));

        $scope = "att-ex:{$ex->id}:{$action}";
        if (! self::confirmTokenValid($a, 'resolve_attendance_exception', $scope, $user)) {
            $effect = $action === 'resolve'
                ? 'marks it fixed — the flag closes with your notes on record'
                : 'dismisses it — recorded as reviewed, no correction applied';
            return [
                'summary' => "About to {$action} {$who}'s {$what} exception on {$ex->exception_date} — {$effect}. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => ['confirm_token' => self::issueConfirmToken('resolve_attendance_exception', $scope, $user), 'expires_minutes' => 10],
            ];
        }

        try {
            $res = app(AttendanceExceptionController::class)->{$action}(
                Request::create('/x', 'POST', ['resolution_notes' => trim((string) ($a['notes'] ?? '')) ?: null]),
                AttendanceException::findOrFail($ex->id)
            );
        } catch (ValidationException $e) {
            return ['summary' => 'Not done: ' . collect($e->errors())->flatten()->first()];
        } catch (HttpException $e) {
            return ['summary' => $e->getMessage() ?: 'Not allowed.'];
        }
        $body = $res->getData(true);
        if ($res->getStatusCode() >= 400) {
            return ['summary' => $body['message'] ?? 'The exception was not updated.'];
        }
        return ['summary' => ($body['message'] ?? 'Done.') . " ({$who}, {$what}, {$ex->exception_date})"];
    }

    /** OPEN exception by id, or employee + optional date. */
    private function pickOpenException(array $a): array
    {
        $ref = trim((string) ($a['exception'] ?? ''));
        if ($ref !== '') {
            $ex = is_numeric($ref) ? AttendanceException::with('employee')->find((int) $ref) : null;
            if (! $ex) {
                return [null, "No attendance exception with id {$ref}."];
            }
            if ($ex->status !== 'OPEN') {
                return [null, 'Exception #{$ref} is already ' . self::hrmWords($ex->status) . ' — it was handled before.'];
            }
            return [$ex, null];
        }
        $empRef = trim((string) ($a['employee'] ?? ''));
        if ($empRef === '') {
            return [null, 'Give me the exception id or the employee — e.g. exception="41" or employee="EMP-0004".'];
        }
        $ep = $this->pickEmployee($empRef);
        if (isset($ep['error'])) {
            return [null, $ep['error']['summary'] ?? 'No employee matched.'];
        }
        $q = AttendanceException::with('employee')->where('employee_id', $ep['employee']->id)
            ->where('status', 'OPEN')->orderBy('exception_date');
        $date = trim((string) ($a['date'] ?? ''));
        if ($date !== '') {
            $q->whereDate('exception_date', $date);
        }
        $rows = $q->get();
        if ($rows->isEmpty()) {
            return [null, "No open exception for {$ep['employee']->name}" . ($date !== '' ? " on {$date}" : '') . '.'];
        }
        if ($rows->count() > 1) {
            $list = $rows->map(fn ($e) => "#{$e->id} ({$e->exception_date}, " . str_replace('_', ' ', strtolower((string) $e->exception_type)) . ')')->implode(', ');
            return [null, "{$ep['employee']->name} has {$rows->count()} open exceptions — give me the id: {$list}."];
        }
        return [$rows->first(), null];
    }

    private function t_generate_timesheets(array $a, $user): array
    {
        $from = trim((string) ($a['from_date'] ?? ''));
        $to = trim((string) ($a['to_date'] ?? ''));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            return ['summary' => 'Both from_date and to_date are required as Y-m-d.'];
        }
        $emp = null;
        if (trim((string) ($a['employee'] ?? '')) !== '') {
            $ep = $this->pickEmployee((string) $a['employee']);
            if (isset($ep['error'])) {
                return $ep['error'];
            }
            $emp = $ep['employee'];
        }
        $who = $emp?->name ?? 'all active employees';

        $scope = "ts-gen:{$emp?->id}:{$from}:{$to}";
        if (! self::confirmTokenValid($a, 'generate_timesheets', $scope, $user)) {
            return [
                'summary' => "About to generate timesheets for {$who}, {$from} → {$to} — existing unlocked timesheets in the range are refreshed. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => ['confirm_token' => self::issueConfirmToken('generate_timesheets', $scope, $user), 'expires_minutes' => 10],
            ];
        }

        try {
            $res = app(AttendanceTimesheetController::class)->generate(Request::create('/x', 'POST', [
                'employee_id' => $emp?->id,
                'from_date' => $from,
                'to_date' => $to,
            ]));
        } catch (ValidationException $e) {
            return ['summary' => 'Not generated: ' . collect($e->errors())->flatten()->first()];
        } catch (HttpException $e) {
            return ['summary' => $e->getMessage() ?: 'Not allowed.'];
        }
        $body = $res->getData(true);
        if ($res->getStatusCode() >= 400) {
            return ['summary' => $body['message'] ?? 'Generation failed.'];
        }
        return ['summary' => $body['message'] ?? 'Timesheets generated.'];
    }

    private function t_timesheet_lock(array $a, $user): array
    {
        $action = strtolower(trim((string) ($a['action'] ?? '')));
        if (! in_array($action, ['lock', 'unlock'], true)) {
            return ['summary' => 'Action must be lock or unlock.'];
        }
        $ep = $this->pickEmployee((string) ($a['employee'] ?? ''));
        if (isset($ep['error'])) {
            return $ep['error'];
        }
        $emp = $ep['employee'];

        $q = AttendanceTimesheet::where('employee_id', $emp->id);
        $from = trim((string) ($a['from_date'] ?? ''));
        $to = trim((string) ($a['to_date'] ?? ''));
        if ($from !== '' && $to !== '') {
            $q->whereDate('period_start', $from)->whereDate('period_end', $to);
        }
        $ts = $q->orderByDesc('period_start')->first();
        if (! $ts) {
            return ['summary' => "No timesheet for {$emp->name}" . ($from !== '' ? " covering {$from} → {$to}" : '') . ' — generate one first with generate_timesheets.'];
        }
        if ($action === 'lock' && $ts->lock_status === 'LOCKED') {
            return ['summary' => "{$emp->name}'s timesheet ({$ts->period_start} → {$ts->period_end}) is already locked."];
        }
        if ($action === 'unlock' && $ts->lock_status !== 'LOCKED') {
            return ['summary' => "{$emp->name}'s timesheet ({$ts->period_start} → {$ts->period_end}) is not locked."];
        }

        $scope = "ts-lock:{$ts->id}:{$action}";
        if (! self::confirmTokenValid($a, 'timesheet_lock', $scope, $user)) {
            $effect = $action === 'lock'
                ? 'the totals freeze so payroll runs against fixed numbers'
                : 'it reopens for recalculation';
            return [
                'summary' => "About to {$action} {$emp->name}'s timesheet ({$ts->period_start} → {$ts->period_end}) — {$effect}. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => ['confirm_token' => self::issueConfirmToken('timesheet_lock', $scope, $user), 'expires_minutes' => 10],
            ];
        }

        $res = app(AttendanceTimesheetController::class)->{$action}(
            Request::create('/x', 'POST', []),
            AttendanceTimesheet::findOrFail($ts->id)
        );
        $body = $res->getData(true);
        if ($res->getStatusCode() >= 400) {
            return ['summary' => $body['message'] ?? "Not {$action}ed."];
        }
        return ['summary' => ($body['message'] ?? 'Done.') . " ({$emp->name}, {$ts->period_start} → {$ts->period_end})"];
    }

    // ==================================================================
    // Document audit + guide
    // ==================================================================

    private function t_document_audit_log(array $a, $user): array
    {
        $params = [];
        if (trim((string) ($a['document'] ?? '')) !== '') {
            $params['employee_document_id'] = (int) $a['document'];
        }
        if (trim((string) ($a['user'] ?? '')) !== '') {
            $u = \App\Models\User::where('name', 'like', '%' . trim((string) $a['user']) . '%')->first();
            if (! $u) {
                return ['summary' => "No user matching '{$a['user']}'."];
            }
            $params['user_id'] = $u->id;
        }
        foreach (['action', 'from', 'to'] as $k) {
            if (trim((string) ($a[$k] ?? '')) !== '') {
                $params[$k] = trim((string) $a[$k]);
            }
        }
        $params['per_page'] = $this->limit($a, 25);

        $res = app(DocumentAuditLogController::class)->index(Request::create('/api/document-audit-logs', 'GET', $params));
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? $body ?? []);
        if ($rows->isEmpty()) {
            return ['summary' => 'No document audit events match those filters.'];
        }
        return [
            'summary' => $rows->count() . ' document audit event(s).',
            'table' => self::tbl(
                [$this->col('when', 'When', 'date'), $this->col('action', 'Action'), $this->col('document', 'Document'), $this->col('by', 'By'), $this->col('detail', 'Detail')],
                $rows->map(fn ($r) => [
                    'when' => $r['created_at'] ?? '—',
                    'action' => self::hrmWords($r['action'] ?? null),
                    'document' => '#' . ($r['employee_document_id'] ?? '?')
                        . (($r['employee_document']['document_type']['name'] ?? null) ? " ({$r['employee_document']['document_type']['name']})" : ''),
                    'by' => $r['user']['name'] ?? 'system',
                    'detail' => trim(implode(' → ', array_filter(
                        [self::hrmWords($r['old_status'] ?? ''), self::hrmWords($r['new_status'] ?? '')],
                        fn ($x) => $x !== '' && $x !== '—'
                    ))) ?: ($r['notes'] ?? '—'),
                ])->all()
            ),
        ];
    }

    private function t_get_hrm_approvals_guide(array $a, $user): array
    {
        return ['summary' => implode("\n", [
            'HRM APPROVAL WORKFLOWS — the maker-checker half of the module:',
            '1. LEAVE — pending_leave_approvals lists the queue; review_leave_request decides approve|reject (reject needs a reason). Approving deducts days from the year balance; the requester can never decide their own request.',
            '2. ADVANCE SALARY — advance_requests (status=pending) shows the queue; review_advance_request decides approve|reject|stall. Approving schedules installments against covering payroll periods; rejecting needs remarks.',
            '3. DOCUMENTS — pending_document_reviews is the HR review queue (search/employee/type/status/expiry filters); review_employee_document decides approve|reject|request_changes on the pending version. The uploader can never review their own file. get_employee_document shows versions + history.',
            '4. ATTENDANCE EXCEPTIONS — attendance_exceptions lists the OPEN flags; resolve_attendance_exception closes one as resolve|ignore with notes. Flags answered by a correction resolve automatically when that correction is approved (review_attendance_correction).',
            '5. TIMESHEETS — generate_timesheets aggregates attendance for a date range (all staff or one employee); timesheet_lock locks/unlocks a period so payroll runs against frozen numbers. attendance_timesheets lists them.',
            '6. AUDIT — document_audit_log is the per-document trail (who did what when); the main audit_trail covers everything else.',
            '7. CONFIRMATION — every decision previews first and needs a confirm_token; tokens are single-use and expire in 10 minutes.',
            '8. STAYS ON THE PAGE — uploading/downloading document files, clock-in/out punches, device ingest, timesheet export, and payslip PDFs.',
        ])];
    }
}
