<?php

namespace Modules\Notifications\Support;

use App\Models\HRMbot\AuditLog;
use App\Support\BranchScope;
use Illuminate\Support\Facades\Auth;

/**
 * One chokepoint for notification-module audit rows. Template edits,
 * gateway changes and manual sends are exactly the actions an attacker
 * would use to turn the messaging layer into a phishing platform —
 * every one of them leaves a record here.
 */
class NtfAudit
{
    public static function log(
        string $action,
        ?string $subjectType,
        ?int $subjectId,
        ?string $subjectName,
        string $description,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?int $branchId = null
    ): void {
        try {
            AuditLog::withoutGlobalScopes()->create([
                'company_id' => BranchScope::companyId(),
                // Attribution follows the subject, never the session —
                // NULL is the default because module acts (settings,
                // templates, company-level sends) are company-level.
                'branch_id' => $branchId,
                'user_id' => Auth::id() ?? self::fallbackUserId(),
                'module' => 'notifications',
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'subject_name' => $subjectName,
                'description' => $description,
                'old_values' => $oldValues,
                'new_values' => $newValues,
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        } catch (\Throwable $ignored) {
            // Auditing must never break the operation it records.
        }
    }

    /**
     * Mask secret-looking values before writing config diffs — an audit
     * trail that stores the credential it protects is worse than none.
     */
    public static function maskSecrets($value)
    {
        // NTF-02 — same structure-aware masking as the API echo; audit
        // rows use '***' since they're write-only (never echoed back).
        return SecretMasker::mask($value, SecretMasker::AUDIT_MASK);
    }

    private static function fallbackUserId(): ?int
    {
        // Console/queue contexts (scheduled sends) have no actor — attribute
        // to the company's first admin so the NOT NULL user_id holds.
        $companyId = (int) BranchScope::companyId();

        return \App\Models\User::withoutGlobalScopes()
            ->where('role', 'admin')
            ->when($companyId, fn ($q) => $q->whereHas('companies', fn ($c) => $c->where('companies.id', $companyId)))
            ->value('id');
    }
}
