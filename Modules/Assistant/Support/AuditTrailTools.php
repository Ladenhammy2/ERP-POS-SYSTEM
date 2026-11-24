<?php

namespace Modules\Assistant\Support;

use App\Http\Controllers\HRMbot\AuditLogController;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

trait AuditTrailTools
{
    // The page's filter dropdowns, verbatim.
    private const AUDIT_MODULES = [
        'employee', 'department', 'payslip', 'payroll_period', 'allowance', 'deduction',
        'document', 'document_type', 'advance_salary', 'leave_type', 'leave_balance',
        'leave_request', 'attendance_event', 'attendance_correction', 'weekly_plan',
        'shift', 'holiday', 'meeting', 'delivery', 'activity', 'user', 'role',
        'permission', 'currency', 'settings', 'auth', 'assistant', 'data_export',
        'notification', 'company', 'pos', 'subscription',
    ];

    private const AUDIT_ACTIONS = [
        'created', 'updated', 'deleted', 'viewed', 'approved', 'rejected',
        'downloaded', 'submitted', 'login', 'logout', 'exported', 'restored',
    ];

    private const AUDIT_TOOLS = [
        'audit_trail' => [
            'description' => 'The Audit Trail page — the tamper-evident activity log of YOUR ACTIVE company: who did what, when, from which IP, under which module, on which subject, with old→new value diffs and "via impersonation" attribution. Scoped like the page: company rows, your accessible branch slice, plus company-level (branch-less) events such as logins and console jobs. Filters: module, action, user_id, from/to dates, free-text search; sort newest-first by default.',
            'parameters' => [
                'module' => ['type' => 'string', 'description' => 'e.g. employee, payslip, user, role, settings, auth, assistant'],
                'action' => ['type' => 'string', 'description' => 'e.g. created, updated, deleted, approved, rejected, login, exported'],
                'user_id' => ['type' => 'integer'],
                'from' => ['type' => 'string', 'description' => 'Y-m-d inclusive'],
                'to' => ['type' => 'string', 'description' => 'Y-m-d inclusive'],
                'search' => ['type' => 'string', 'description' => 'matches module, action, subject, description, IP, user name/email'],
                'sort' => ['type' => 'string', 'enum' => ['created_at', 'user', 'module', 'action', 'subject_name']],
                'dir' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'reports.audit_trail', 'handler' => 't_audit_trail',
        ],
        'get_audit_entry' => [
            'description' => 'One audit row by audit_id, with everything the detail modal shows plus the fields it hides: actor + impersonator, module/action, subject, description, IP and user agent, the full old_values→new_values JSON diff, branch attribution, and whether the row is sealed in the tamper-evident hash chain (row_hash present).',
            'parameters' => ['audit_id' => ['type' => 'integer', 'required' => true]],
            'permission' => 'reports.audit_trail', 'handler' => 't_get_audit_entry',
        ],
        'verify_audit_chain' => [
            'description' => 'Recompute the audit hash chain — the same check `php artisan audit:verify-chain` runs. Every row is sha256(prev_hash | canonical payload); deleting or editing any audited event breaks every subsequent link. Returns verified row count, legacy un-hashed rows, and the first broken row id if tampering is detected. Reports counts only — no row content crosses companies.',
            'parameters' => [],
            'permission' => 'reports.audit_trail', 'handler' => 't_verify_audit_chain',
        ],
        'get_audit_trail_guide' => [
            'description' => 'Complete Audit Trail page guide: what gets logged and by whom, the columns and badges, every filter (module/action dropdowns, date range, search), the detail modal with old→new diffs, the impersonation badge, company+branch scoping and why logins still show for restricted viewers, the tamper-evident hash chain and audit:verify-chain, real exports (which are themselves audited), retention, and what the log deliberately cannot do.',
            'parameters' => [],
            'permission' => null, 'handler' => 't_get_audit_trail_guide',
        ],
    ];

    private function auditRequest(array $params): Request
    {
        $request = Request::create('/api/audit-logs', 'GET', $params);
        $request->setLaravelSession(request()->hasSession() ? request()->session() : app('session')->driver());
        return $request;
    }

    private function t_audit_trail(array $a, $actor): array
    {
        $v = Validator::make($a, [
            'module' => 'sometimes|string|max:60',
            'action' => 'sometimes|string|max:40',
            'user_id' => 'sometimes|integer|min:1',
            'from' => 'sometimes|date_format:Y-m-d',
            'to' => 'sometimes|date_format:Y-m-d|after_or_equal:from',
            'search' => 'sometimes|string|max:200',
            'sort' => 'sometimes|in:created_at,user,module,action,subject_name',
            'dir' => 'sometimes|in:asc,desc',
            'page' => 'sometimes|integer|min:1|max:100000',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        if ($v->fails()) return ['error' => $v->errors()->first()];
        $v = $v->validated();

        $params = ['page' => (int) ($v['page'] ?? 1), 'per_page' => min(max((int) ($v['per_page'] ?? 25), 1), 100),
            'sort' => $v['sort'] ?? 'created_at', 'dir' => $v['dir'] ?? 'desc'];
        foreach (['module', 'action', 'user_id', 'from', 'to', 'search'] as $f) {
            if (isset($v[$f]) && $v[$f] !== '') $params[$f] = $v[$f];
        }

        try {
            $body = app(AuditLogController::class)->index($this->auditRequest($params))->getData(true);
        } catch (HttpException $e) {
            return ['error' => $e->getMessage() ?: 'Forbidden.'];
        }

        $rows = collect($body['data'] ?? [])->map(fn ($r) => [
            'id' => $r['id'],
            'user' => $r['user']['name'] ?? 'System',
            'user_email' => $r['user']['email'] ?? null,
            'impersonator' => $r['impersonator']['name'] ?? null,
            'module' => $r['module'], 'action' => $r['action'],
            'subject_type' => $r['subject_type'], 'subject_name' => $r['subject_name'],
            'description' => $r['description'], 'ip_address' => $r['ip_address'],
            'branch_id' => $r['branch_id'], 'created_at' => $r['created_at'],
        ]);

        return ['summary' => $body['total'].' audit events'.(! empty($params['search']) ? " matching '{$params['search']}'" : '')
            .' in your company'.($body['total'] ? ' — newest first' : '').'.',
            'data' => Arr::except($body, 'data') + [
                'module_values' => self::AUDIT_MODULES,
                'action_values' => self::AUDIT_ACTIONS,
            ],
            'table' => ['columns' => ['id', 'user', 'impersonator', 'module', 'action', 'subject_name', 'description', 'ip_address', 'created_at'],
                'rows' => $rows->all()]];
    }

    private function t_get_audit_entry(array $a, $actor): array
    {
        $v = Validator::make($a, ['audit_id' => 'required|integer|min:1']);
        if ($v->fails()) return ['error' => $v->errors()->first()];
        // The model's BelongsToCompany global scope applies the session
        $v = $v->validated();
        // company AND the actor's branch slice (shared NULL-branch rows
        // stay visible) — an out-of-scope id simply does not resolve.
        $log = AuditLog::with('user:id,name,email', 'impersonator:id,name')->find($v['audit_id']);
        if (! $log) return ['error' => 'Audit entry not found — it is outside your company or accessible branch slice (or never existed).'];

        $data = $log->toArray();
        $data['sealed_in_chain'] = $log->row_hash !== null;
        $data['via_impersonation'] = $log->impersonated_by !== null;
        unset($data['prev_hash'], $data['row_hash']); // chain internals — presence is reported, not the hashes
        return ['summary' => "[{$log->created_at}] ".($log->user?->name ?? 'System')
            .($log->impersonator ? " (via impersonation: {$log->impersonator->name})" : '')
            ." — {$log->action} on {$log->module}".($log->subject_name ? " ({$log->subject_name})" : '')
            .($data['sealed_in_chain'] ? ' — chain-sealed.' : ' — legacy un-hashed row.'),
            'data' => $data];
    }

    private function t_verify_audit_chain(array $a, $actor): array
    {
        $r = AuditLog::verifyChain();
        // The chain is platform-wide. A tenant viewer gets their own
        // company's row counts, never global volumes or a foreign row's id.
        $platform = $actor->isSuperadmin();
        $foreignBreak = ! $platform && ! $r['ok']
            && (int) ($r['first_bad_company_id'] ?? 0) !== (int) session('current_company_id');
        if (! $platform) {
            $r = Arr::except($r, ['checked', 'legacy', 'first_bad_company_id'])
                + ['checked' => $r['checked_in_company'], 'legacy' => $r['legacy_in_company']];
            if ($foreignBreak) {
                unset($r['first_bad_id']); // a foreign row's id stays platform-side
                $r['first_bad_foreign'] = true;
            }
        }

        $summary = $r['ok']
            ? "Audit chain intact — {$r['checked']} hashed rows verified".($platform ? '' : ' in your company')
              .($r['legacy'] ? " ({$r['legacy']} legacy un-hashed rows skipped)" : '').'. No tampering detected.'
            : ($platform
                ? "AUDIT CHAIN BROKEN at audit row #{$r['first_bad_id']} — {$r['checked']} rows verified before the break"
                  .($r['legacy'] ? ", {$r['legacy']} legacy rows skipped" : '')
                  .'. An audited event was edited or deleted after the fact; treat the trail as evidence-compromised.'
                : ($foreignBreak
                    ? "AUDIT CHAIN BROKEN — {$r['checked']} of your company's rows verified before the break"
                      .'. The tampered row belongs to another tenant, which also signals your chain is suspect upstream — escalate to the platform owner.'
                    : "AUDIT CHAIN BROKEN at audit row #{$r['first_bad_id']} — {$r['checked']} of your company's rows verified before the break"
                      .'. An audited event was edited or deleted after the fact; treat the trail as evidence-compromised and escalate to the platform owner.'));

        return ['summary' => $summary, 'data' => $r + ['command' => 'php artisan audit:verify-chain']];
    }

    private function t_get_audit_trail_guide(array $a, $actor): array
    {
        return array_filter(['summary' => 'Audit Trail — the company\'s tamper-evident activity log.', 'title' => 'Audit Trail — complete guide', 'steps' => [
            'Every meaningful write in the system lands here: creates, updates, deletes, approvals, rejections, submissions, downloads, exports, logins and logouts — each stamped with the acting user, module, action, subject, description, IP address, timestamp and (when it applies) the impersonating platform owner.',
            'Columns mirror the page: User (with email and an amber "via impersonation" badge), Module and Action as colored badges, Subject (name + type), Description, and a View Details action per row.',
            'The detail modal is the evidence view: actor and impersonator, module/action/subject, IP, timestamp, description, and the OLD vs NEW value JSON — the before/after diff for every change.',
            'Filters: a module dropdown (employee, department, payslip, payroll_period, allowance, deduction, document, document_type, advance_salary, leave_type, leave_balance, leave_request, attendance_event, attendance_correction, weekly_plan, shift, holiday, meeting, delivery, activity, user, role, permission, currency, settings, auth — plus assistant and data_export rows the page groups naturally), an action dropdown, a user_id filter, a date range, and free-text search over module, action, subject, description, IP and user name/email.',
            'Scope is enforced by the model, not the page: rows belong to YOUR active company. Branch-restricted viewers see only their branch slice — EXCEPT company-level events (logins, console jobs, queued work) which carry no branch and stay visible to every audit viewer, otherwise whole event classes would silently disappear. The row is attributed to the SUBJECT\'s branch, not the actor\'s — a manager pinned to branch A who approves branch B\'s request logs under B.',
            'Impersonation is honest: when the platform owner works inside your company via impersonation, every action they take is tagged with their real identity — there is no invisible admin.',
            'Exports are real (CSV/JSON/PDF/print) but export.view-gated — and every export writes ANOTHER audit row (module data_export) naming the format, endpoint and actor. The log audits itself.',
            'Tamper evidence: every row is sealed in a global hash chain — row_hash = sha256(prev_hash + canonical payload). Editing or deleting any audited event breaks every subsequent link. `php artisan audit:verify-chain` (or the verify_audit_chain tool) recomputes the chain and reports the first broken row. Rows written before the chain existed are counted as legacy, not failures.',
            'The log is append-only by design: there is no edit or delete affordance anywhere — not on the page, not through the API, not through the assistant. Audit rows survive even when the company is deleted (they detach to NULL). Retention is permanent.',
            'Sorting defaults to newest-first; user, module, action and subject columns also sort. Page size follows your company\'s default pagination setting.',
            'Assistant tool calls land here too — module "assistant" — with the tool name and its summary (never full payloads), so the AI\'s actions are as auditable as a human\'s.',
            'What is NOT here: the document-version audit feed (api/document-audit-logs) lives with the Documents page; and this is a read surface — proving what happened, not changing it.',
        ], 'action' => $actor->hasPermission('reports.audit_trail') ? ['type' => 'navigate', 'key' => 'reports.audit_trail', 'label' => 'Audit Trail'] : null], fn ($v) => $v !== null);
    }
}
