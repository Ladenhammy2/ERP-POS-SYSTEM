<?php

namespace Modules\Repair\Services;

use App\Models\HRMbot\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Repair-module audit writer.
 *
 * Fail-closed by design: callers write inside the same transaction as the
 * change they record, so if the audit row can't be stored the change rolls
 * back with it. Evidence-bearing actions (credential reveals, edits to
 * intake facts, archives, exports) must never succeed silently.
 */
final class RepairAudit
{
    public static function log(
        string $action,
        ?Model $subject,
        string $description,
        ?array $old = null,
        ?array $new = null,
        string $subjectType = 'JobSheet',
        ?string $subjectName = null,
    ): void {
        AuditLog::create([
            'company_id' => $subject?->company_id ?? session('current_company_id'),
            // Subject-attributed: the record's own branch, verbatim — a
            // NULL-branch subject (company-level job, shared master) or a
            // null subject (bulk export) stamps NULL, never the actor's
            // session location.
            'branch_id' => $subject?->branch_id,
            'user_id' => Auth::id(),
            'module' => 'repair',
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subject?->getKey(),
            'subject_name' => $subjectName ?? ($subject?->job_sheet_no ?? $subject?->invoice_no ?? null),
            'description' => $description,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
