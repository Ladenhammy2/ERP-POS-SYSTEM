<?php

namespace Modules\Accounting\Console\Commands;

use App\Models\HRMbot\AuditLog;
use Modules\Accounting\Services\LedgerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tie-out between denormalized acc_accounts.current_balance and the source
 * of truth (Σ posted journal lines per account). Drift means something
 * bypassed the posting path — a botched repair, a manual UPDATE, an
 * interrupted transaction — and every report built on current_balance is
 * wrong by that amount.
 *
 * --fix rewrites current_balance to the computed expectation and audits
 * each correction. Without it the command is read-only; exit code is 1
 * whenever drift is found so schedulers/monitoring can alert on it.
 */
class AccountingVerifyCommand extends Command
{
    protected $signature = 'accounting:verify
        {--company= : Limit to a single company id}
        {--fix : Rewrite drifted balances to the computed expectation}';

    protected $description = 'Verify acc_accounts.current_balance against the sum of posted journal lines';

    public function handle(LedgerService $ledger): int
    {
        $fix = (bool) $this->option('fix');
        $companyId = $this->option('company') ? (int) $this->option('company') : null;

        $companyIds = $companyId
            ? collect([$companyId])
            : DB::table('acc_accounts')->distinct()->pluck('company_id');

        $totalDrift = 0;

        foreach ($companyIds as $cid) {
            $drift = $fix
                ? $this->repairAndAudit($ledger, (int) $cid)
                : $ledger->verifyBalances((int) $cid);

            $totalDrift += count($drift);
            if (empty($drift)) {
                continue;
            }

            $this->warn(__('Company :cid: :n drifted account(s):verb', [
                'cid' => $cid, 'n' => count($drift),
                'verb' => $fix ? __(' — corrected') : '',
            ]));
            $this->table(
                ['Account', 'Name', 'Expected', 'Actual', 'Drift'],
                array_map(fn ($r) => [
                    $r['account_number'],
                    $r['name'],
                    number_format($r['expected'], 4),
                    number_format($r['actual'], 4),
                    number_format($r['drift'], 4),
                ], $drift)
            );
        }

        if ($totalDrift === 0) {
            $this->info(__('All account balances tie out to posted journal lines.'));
            return self::SUCCESS;
        }

        if (! $fix) {
            $this->warn(__(':n drifted balance(s) found — run with --fix to correct.', ['n' => $totalDrift]));
        } else {
            $this->info(__(':n balance(s) corrected to match posted journal lines.', ['n' => $totalDrift]));
        }

        return self::FAILURE;
    }

    /**
     * Apply the computed expectation and leave an audit row per corrected
     * account — a balance rewrite is exactly the kind of event an auditor
     * must be able to attribute.
     */
    private function repairAndAudit(LedgerService $ledger, int $companyId): array
    {
        $fixed = $ledger->repairBalances($companyId);

        foreach ($fixed as $row) {
            try {
                AuditLog::withoutGlobalScopes()->create([
                    'company_id' => $companyId,
                    'branch_id' => null,
                    'user_id' => null,
                    'module' => 'accounting_verify',
                    'action' => 'balance_corrected',
                    'subject_type' => 'Account',
                    'subject_id' => $row['account_id'],
                    'subject_name' => "{$row['account_number']} {$row['name']}",
                    'description' => 'current_balance corrected to match posted journal lines',
                    'old_values' => ['current_balance' => $row['actual']],
                    'new_values' => ['current_balance' => $row['expected']],
                ]);
            } catch (\Throwable $ignored) {
            }
        }

        return $fixed;
    }
}
