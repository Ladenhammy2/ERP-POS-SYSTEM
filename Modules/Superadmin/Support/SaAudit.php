<?php

namespace Modules\Superadmin\Support;

use App\Models\HRMbot\AuditLog;
use Illuminate\Support\Facades\Auth;

/**
 * SA-04 — one writer for every superadmin audit row. Money- and
 * config-changing console actions (payments, packages, coupons,
 * affiliates, settings, broadcasts) MUST leave a trail: actor, action,
 * subject, before/after values, IP and user agent.
 *
 * `company_id` is nullable on audit_logs (preserved-on-delete) — for
 * tenant-scoped actions pass the affected company's id so the row is
 * attributable; platform-level rows (packages, settings) default to the
 * actor's session company or NULL.
 */
final class SaAudit
{
    /**
     * @param array<string, mixed>|null $oldValues
     * @param array<string, mixed>|null $newValues
     */
    public static function write(
        string $action,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $subjectName = null,
        ?string $description = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?int $companyId = null,
        ?int $actorId = null,
    ): void {
        AuditLog::create([
            'company_id' => $companyId ?? session('current_company_id'),
            'user_id' => $actorId ?? Auth::id(),
            'module' => 'superadmin',
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'subject_name' => $subjectName,
            'description' => $description,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
