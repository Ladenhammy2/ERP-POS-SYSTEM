<?php

namespace Modules\Accounting\Console\Commands;

use Modules\Accounting\Exceptions\ClosedAccountingPeriodException;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\LedgerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Repair posted journals whose operational source record no longer exists —
 * leftovers from deletes that bypassed voidSource (module disabled, hard
 * deletes, pre-reversal-trail data).
 *
 * Retention rule: posted journals are NEVER hard-deleted. Orphans are
 * voided via reversal, so the original row, the 'voided' marker and the
 * posted reversal all stay in the ledger — the same trail voidSource
 * leaves for normal deletions. Orphans sitting in closed periods are
 * skipped: a filed period is not rewritten by a cleanup job; fix it with
 * a correcting entry in the open period.
 *
 * Orphan journal_reversal rows (their target journal is gone) are only
 * listed: they are the surviving audit trail and already net to zero —
 * removing them would re-add balances.
 *
 * Safe to re-run: only orphans are touched, voided journals idempotently.
 * Use --dry-run to list what would be voided without writing.
 */
class AccountingRepairCommand extends Command
{
    protected $signature = 'accounting:repair
        {--dry-run : List orphan journals without voiding}
        {--company= : Limit to a single company id}';

    protected $description = 'Void posted journals left behind by deleted records and report orphan reversal journals';

    /** journal source_type => operational table */
    private const SOURCES = [
        'pos_sale' => 'sales',
        'pos_sale_payment' => 'sale_payments',
        'sales_return' => 'sales_returns',
        'goods_received' => 'goods_received_notes',
        'purchase_payment' => 'purchase_payments',
        'expense' => 'expenses',
        'expense_payment' => 'expense_payments',
        'stock_adjustment' => 'stock_adjustment_headers',
        'payslip_accrual' => 'payslips',
        'payslip_payment' => 'payslips',
        'pos_register_movement' => 'pos_register_movements',
        'pos_register_variance' => 'pos_registers',
        'advance_salary' => 'advance_salary_requests',
    ];

    private int $voided = 0;
    private int $skippedClosed = 0;

    public function handle(LedgerService $ledger): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $companyId = $this->option('company') ? (int) $this->option('company') : null;

        if ($dryRun) {
            $this->warn(__('Dry run — nothing will be voided.'));
        }

        // 1. Posted journals whose source record is gone (hard- or
        //    soft-deleted) — void them via reversal so the audit trail
        //    survives and balances unwind. Posted rows only: 'voided'
        //    rows are already the deliberate trail.
        foreach (self::SOURCES as $sourceType => $table) {
            $hasSoftDelete = Schema::hasColumn($table, 'deleted_at');

            Journal::withoutGlobalScopes()
                ->where('source_type', $sourceType)
                ->where('status', 'posted')
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->get(['id', 'journal_no', 'company_id', 'source_id', 'entry_date', 'status', 'branch_id', 'reference_number'])
                ->each(function ($journal) use ($table, $hasSoftDelete, $sourceType, $dryRun, $ledger) {
                    $exists = \Illuminate\Support\Facades\DB::table($table)
                        ->where('id', $journal->source_id)
                        ->when($hasSoftDelete, fn ($q) => $q->whereNull('deleted_at'))
                        ->exists();

                    if ($exists) {
                        return;
                    }

                    $this->voidOrphan($ledger, $journal, $sourceType, $dryRun);
                });
        }

        // 2. Orphan reversal journals whose target journal is already gone —
        //    listed only. They are the surviving audit trail of a deleted
        //    original and already net to zero; touching them corrupts more.
        $orphanReversals = Journal::withoutGlobalScopes()
            ->where('source_type', 'journal_reversal')
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->whereNotIn('source_id', Journal::withoutGlobalScopes()->select('id'))
            ->get(['id', 'journal_no', 'company_id', 'source_id', 'status']);

        $orphanReversals->each(fn ($journal) =>
            $this->line("  (kept) {$journal->journal_no} | journal_reversal#{$journal->source_id} | {$journal->status}")
        );

        if ($this->skippedClosed) {
            $this->warn(__(':n orphan(s) sit in closed periods — skipped. ', ['n' => $this->skippedClosed])
                . 'Void them with a correcting entry in the open period instead.');
        }

        $this->info(__('Done — :n journal(s) ' . ($dryRun ? __('would be voided') : __('voided')), ['n' => $this->voided])
            . ", {$orphanReversals->count()} orphan reversal(s) listed.");

        return self::SUCCESS;
    }

    private function voidOrphan(LedgerService $ledger, Journal $journal, string $sourceType, bool $dryRun): void
    {
        if ($dryRun) {
            $this->line("  {$journal->journal_no} | {$sourceType}#{$journal->source_id} | posted");
            $this->voided++;
            return;
        }

        try {
            $reversal = $ledger->reverse(
                $journal->load('lines'),
                "Orphaned source record removed: {$sourceType} #{$journal->source_id}"
            );
            $this->line("  {$journal->journal_no} | {$sourceType}#{$journal->source_id} | voided via {$reversal->journal_no}");
            $this->voided++;
        } catch (ClosedAccountingPeriodException $e) {
            $this->skippedClosed++;
        } catch (\Throwable $e) {
            $this->warn("  {$journal->journal_no} | {$sourceType}#{$journal->source_id} | skipped: {$e->getMessage()}");
        }
    }
}
