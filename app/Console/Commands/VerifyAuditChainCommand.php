<?php

namespace App\Console\Commands;

use App\Models\HRMbot\AuditLog;
use Illuminate\Console\Command;

/**
 * F15a — recompute the audit_logs hash chain and report the first row that
 * fails verification. Run nightly and/or before compliance exports; a
 * non-zero exit code means the trail has been tampered with (or corrupted).
 */
class VerifyAuditChainCommand extends Command
{
    // scope-exempt: integrity check spans the entire audit hash chain by design; read-only, returns nothing tenant-specific.

    protected $signature = 'audit:verify-chain';

    protected $description = 'Verify the audit_logs hash chain (detect deleted or mutated audit rows)';

    public function handle(): int
    {
        $result = AuditLog::verifyChain();

        if ($result['ok']) {
            $this->info(__('Audit chain intact — :p1 hashed rows verified', ['p1' => $result['checked']])
                . ($result['legacy'] ? ", {$result['legacy']} legacy un-hashed rows skipped" : '') . '.');

            return self::SUCCESS;
        }

        $this->error(__('Audit chain BROKEN at audit_logs.id = :p1', ['p1' => $result['first_bad_id']])
            . " ({$result['checked']} rows verified before the break; {$result['legacy']} legacy rows).");

        return self::FAILURE;
    }
}
