<?php

namespace Modules\Accounting\Console\Commands;

use Modules\Accounting\Models\Journal;
use App\Models\HRMbot\Payslip;
use Modules\Accounting\Services\PostingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Re-post payslip accrual + payment journals through the CURRENT
 * PostingService logic. Use after a posting-rule change (e.g. dual-currency
 * payroll support) to correct journals that were written by older code.
 *
 * Each document is re-posted via LedgerService::repost — the superseded
 * journal is hard-deleted and its balance impact unwound in the same
 * transaction, so the command is idempotent and safe to re-run.
 *
 * --dry-run previews old vs new line sets without persisting anything
 * (each repost is rolled back after capture).
 */
class PayrollRepostCommand extends Command
{
    protected $signature = 'accounting:repost-payroll
        {--company= : Limit to a single company id}
        {--payslip= : Limit to a single payslip id}
        {--dry-run : Preview old vs new journal lines without writing}';

    protected $description = 'Re-post payslip accrual and payment journals with the current posting logic (dual-currency aware)';

    private int $reposted = 0;

    private int $unchanged = 0;

    private int $failed = 0;

    public function handle(PostingService $posting): int
    {
        $companyId = $this->option('company') ? (int) $this->option('company') : null;
        $payslipId = $this->option('payslip') ? (int) $this->option('payslip') : null;
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn(__('Dry run — journals will be previewed then rolled back.'));
        }

        Payslip::withoutGlobalScopes()
            ->whereIn('status', ['approved', 'paid'])
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->when($payslipId, fn ($q) => $q->where('id', $payslipId))
            ->orderBy('id')
            ->chunkById(200, function ($payslips) use ($dryRun, $posting) {
                foreach ($payslips as $payslip) {
                    $this->repostSource($posting, $payslip, 'payslip_accrual', $dryRun,
                        fn () => $posting->postPayslipAccrual($payslip));

                    if ($payslip->status === 'paid') {
                        $this->repostSource($posting, $payslip, 'payslip_payment', $dryRun,
                            fn () => $posting->postPayslipPayment($payslip));
                    }
                }
            });

        $this->newLine();
        $this->info(__('Done — :n journal(s) :verb, :u unchanged, :f failed (see acc_posting_failures).', [
            'n' => $this->reposted,
            'verb' => $dryRun ? __('would change') : __('reposted'),
            'u' => $this->unchanged,
            'f' => $this->failed,
        ]));

        return self::SUCCESS;
    }

    /**
     * Preview or apply a repost for one source document. In dry-run mode the
     * post runs inside a transaction that is rolled back after the new line
     * set is captured — the preview is the real result, not an estimate.
     */
    private function repostSource(PostingService $posting, Payslip $payslip, string $sourceType, bool $dryRun, callable $fn): void
    {
        $old = $this->journalSnapshot($sourceType, (int) $payslip->id, (int) $payslip->company_id);

        if ($dryRun) {
            DB::beginTransaction();
            try {
                $journal = $fn();
                $new = $journal ? $this->lineSet($journal->fresh('lines')) : [];
            } finally {
                DB::rollBack();
            }
        } else {
            $journal = $fn();
            $new = $journal ? $this->lineSet($journal->fresh('lines')) : [];
        }

        if ($journal === null && empty($old)) {
            $this->unchanged++;
            return;
        }

        if ($journal === null && !empty($old)) {
            // Repost produced nothing (zero/negative totals) but a journal
            // exists — post() only deletes when a replacement succeeds, so
            // the old journal is still there and flagged for review.
            $this->warn("  payslip#{$payslip->id} {$sourceType}: post returned null with existing journal {$old['journal_no']} — left in place, check acc_posting_failures");
            $this->failed++;
            return;
        }

        if ($this->linesEqual($old['lines'] ?? [], $new)) {
            $this->unchanged++;
            return;
        }

        $this->reposted++;
        $this->line("  payslip#{$payslip->id} {$sourceType} ({$payslip->currency_code}/{$payslip->currency_code_2}):");
        $this->printJournal($old, 'OLD', $dryRun);
        $this->printJournal([
            'journal_no' => $journal?->journal_no ?? '(none)',
            'lines' => $new,
        ], $dryRun ? 'NEW (preview)' : 'NEW', $dryRun);
    }

    private function journalSnapshot(string $sourceType, int $sourceId, int $companyId): ?array
    {
        $journal = Journal::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('status', 'posted')
            ->with('lines')
            ->first();

        return $journal ? [
            'journal_no' => $journal->journal_no,
            'lines' => $this->lineSet($journal),
        ] : null;
    }

    /** Comparable line set: [account_id, debit, credit] sorted by account. */
    private function lineSet(Journal $journal): array
    {
        return $journal->lines
            ->map(fn ($l) => [
                'account_id' => (int) $l->account_id,
                'account' => $l->account?->account_number . ' ' . $l->account?->name,
                'debit' => round((float) $l->debit, 4),
                'credit' => round((float) $l->credit, 4),
            ])
            ->sortBy('account_id')
            ->values()
            ->all();
    }

    private function linesEqual(array $a, array $b): bool
    {
        return collect($a)->map(fn ($l) => [$l['account_id'], $l['debit'], $l['credit']])->all()
            === collect($b)->map(fn ($l) => [$l['account_id'], $l['debit'], $l['credit']])->all();
    }

    private function printJournal(?array $journal, string $tag, bool $dryRun): void
    {
        if (!$journal) {
            $this->line("    {$tag}: (no journal)");
            return;
        }
        $this->line("    {$tag} {$journal['journal_no']}:");
        foreach ($journal['lines'] as $l) {
            $side = $l['debit'] > 0 ? 'Dr ' . $l['debit'] : 'Cr ' . $l['credit'];
            $this->line("      {$side}  {$l['account']}");
        }
    }
}
