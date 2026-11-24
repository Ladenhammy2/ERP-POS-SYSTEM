<?php

namespace Modules\Accounting\Services;

use App\Support\BranchScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\JournalLine;
use Modules\Accounting\Models\ReconLine;
use Modules\Accounting\Models\ReconMatch;
use Modules\Accounting\Models\ReconStatement;

/**
 * Statement-reconciliation domain logic.
 *
 * One statement line resolves exactly once — matched to a SET of posted
 * journal lines on the same payment account (one bank movement can
 * aggregate many ledger payments), or booked through a write-off draft
 * journal for bank movements the ledger never saw. A journal line is
 * claimed once globally — acc_recon_matches.journal_line_id is UNIQUE, so
 * concurrent matches can't double-claim.
 */
class ReconciliationService
{
    /** Auto-match window: statement and journal dates may drift this far. */
    public const MATCH_TOLERANCE_DAYS = 3;

    /** Signed amounts must agree to within this for a one-to-one auto-match. */
    public const AMOUNT_TOLERANCE = 0.005;

    /** Statement arithmetic tolerance (expected vs declared closing). */
    public const TIE_TOLERANCE = 0.01;

    public function __construct(private LedgerService $ledger) {}

    /** Every journal line already claimed by any statement line, globally. */
    public function claimedJournalLineIds(): \Illuminate\Support\Collection
    {
        return ReconMatch::withoutGlobalScopes()->pluck('journal_line_id');
    }

    /**
     * Posted, unclaimed journal lines on the statement's account inside the
     * period window (± tolerance on both ends) — the match picker's pool.
     * Restricted users only see lines on journals inside their branches:
     * a match claims the journal line globally, so it must be claimable
     * only within the actor's slice.
     */
    public function candidates(ReconStatement $statement, int $limit = 500): \Illuminate\Support\Collection
    {
        $claimed = $this->claimedJournalLineIds();
        $accessible = BranchScope::accessibleIds();

        return JournalLine::query()
            ->select(['acc_journal_lines.*', 'j.journal_no', 'j.entry_date', 'j.branch_id as journal_branch_id', 'j.id as journal_id'])
            ->join('acc_journals as j', 'j.id', '=', 'acc_journal_lines.journal_id')
            ->where('j.status', 'posted')
            ->where('j.company_id', $statement->company_id)
            ->where('acc_journal_lines.account_id', $statement->account_id)
            ->when($accessible !== null, fn ($q) => $q->whereIn('j.branch_id', $accessible ?: [-1]))
            ->whereBetween('j.entry_date', [
                $statement->period_start->copy()->subDays(self::MATCH_TOLERANCE_DAYS)->toDateString(),
                $statement->period_end->copy()->addDays(self::MATCH_TOLERANCE_DAYS)->toDateString(),
            ])
            ->when($claimed->isNotEmpty(), fn ($q) => $q->whereNotIn('acc_journal_lines.id', $claimed))
            ->orderBy('j.entry_date')
            ->orderBy('acc_journal_lines.id')
            ->limit($limit)
            ->get();
    }

    /**
     * Auto-match open (never-touched) lines one-to-one: same signed amount
     * within tolerance, journal entry date within ± tolerance of the line
     * date, closest date wins. Aggregate bank lines stay manual — a human
     * picks the journal lines that sum to the deposit.
     */
    public function autoMatch(ReconStatement $statement): int
    {
        $used = $this->claimedJournalLineIds();
        $matched = 0;

        $statement->lines()
            ->where('status', ReconLine::STATUS_OPEN)
            ->whereDoesntHave('matches')
            ->orderBy('line_date')
            ->orderBy('id')
            ->get()
            ->each(function (ReconLine $line) use ($statement, &$used, &$matched) {
                $journalLine = $this->findSingleCandidate($statement, $line, $used);
                if (! $journalLine) {
                    return;
                }

                // A concurrent match may have claimed this candidate between
                // our snapshot and the insert — the unique index turns that
                // into an abort(422); skip the line and keep matching the rest.
                try {
                    $this->attach($line, [(int) $journalLine->id], 'auto');
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    return;
                }
                $line->syncStatus();
                $used->push($journalLine->id);
                $matched++;
            });

        return $matched;
    }

    /**
     * Attach 1..N journal lines to one statement line. Validations live
     * here so both manual match and auto-match share them. Runs inside a
     * transaction with the recon line locked; the UNIQUE index on
     * journal_line_id is the hard guarantee against double claims.
     */
    public function attachMatches(ReconStatement $statement, ReconLine $line, array $journalLineIds, string $type = 'manual'): int
    {
        $ids = array_values(array_unique(array_map('intval', $journalLineIds)));

        return DB::transaction(function () use ($statement, $line, $ids, $type) {
            $line = ReconLine::whereKey($line->id)->lockForUpdate()->firstOrFail();

            // Two distinct failure modes: a line that isn't a posted line
            // on this account is a data problem (422); a valid line living
            // on a journal outside the actor's branches is an access
            // violation (403) — a match claims it globally, so the claim
            // must only ever be possible inside the actor's slice.
            // A fully-covered line can't take more journal lines — swapping
            // means unmatch first. Over-coverage is a data error, never a
            // pass (isResolved agrees).
            abort_if($line->isResolved(), 422, 'Line is already fully covered — unmatch a journal line first.');

            $valid = $this->validJournalLineIds($statement, $ids, (float) $line->amount > 0);
            $missing = array_diff($ids, $valid);
            abort_if($missing, 422, 'Some journal lines are not posted, on this account, or in this direction.');

            $accessible = BranchScope::accessibleIds();
            if ($accessible !== null) {
                $inBranch = $this->branchScopedIds($valid, $accessible);
                abort_if(array_diff($valid, $inBranch), 403, 'A journal line is outside your assigned branches.');
            }

            $claimed = ReconMatch::withoutGlobalScopes()->whereIn('journal_line_id', $ids)->pluck('journal_line_id');
            abort_if($claimed->isNotEmpty(), 422, 'A journal line is already matched to a statement line.');

            $this->attach($line, $ids, $type);
            $line->syncStatus();

            return count($ids);
        });
    }

    /** Remove one match, or all matches on the line when no match id given. */
    public function detach(ReconLine $line, ?int $matchId = null): void
    {
        DB::transaction(function () use ($line, $matchId) {
            $line = ReconLine::whereKey($line->id)->lockForUpdate()->firstOrFail();

            $line->matches()
                ->when($matchId, fn ($q) => $q->whereKey($matchId))
                ->delete();

            $line->refresh();
            $line->syncStatus();
        });
    }

    /**
     * Book an unexplained bank movement as a draft journal — maker-checker:
     * it only moves money once approved in the Journals tab. Inflow debits
     * the payment account / credits the contra; outflow mirrors it.
     * source_type+source_id pin the journal to this line.
     */
    public function writeOff(ReconStatement $statement, ReconLine $line, int $contraAccountId, ?string $memo = null, ?string $entryDate = null): Journal
    {
        $contra = Account::withoutGlobalScopes()
            ->where('company_id', $statement->company_id)
            ->where('is_active', true)
            ->where('account_sub_type', 'not like', '%_group')
            ->findOrFail($contraAccountId);
        abort_if((int) $contra->id === (int) $statement->account_id, 422, 'Cannot write off to the statement account itself.');

        return DB::transaction(function () use ($statement, $line, $contra, $memo, $entryDate) {
            $line = ReconLine::whereKey($line->id)->lockForUpdate()->firstOrFail();
            abort_if($line->booked_journal_id !== null, 422, 'Line is already booked.');

            $amount = abs((float) $line->amount);
            $inflow = (float) $line->amount > 0;
            $lineMemo = $memo ?: trim(($line->description ?: 'Statement line') . ' — ' . ($line->reference ?: "recon {$statement->id}"));

            $journal = $this->ledger->draft([
                'company_id' => $statement->company_id,
                'branch_id' => $statement->branch_id,
                'entry_date' => $entryDate ?: $line->line_date->toDateString(),
                'reference_number' => $line->reference ?: null,
                'source_type' => 'recon_line',
                'source_id' => $line->id,
                'memo' => $lineMemo,
                'lines' => $inflow
                    ? [
                        ['account_id' => $statement->account_id, 'debit' => $amount, 'memo' => $lineMemo],
                        ['account_id' => $contra->id, 'credit' => $amount, 'memo' => $lineMemo],
                    ]
                    : [
                        ['account_id' => $contra->id, 'debit' => $amount, 'memo' => $lineMemo],
                        ['account_id' => $statement->account_id, 'credit' => $amount, 'memo' => $lineMemo],
                    ],
            ]);

            $line->update([
                'booked_journal_id' => $journal->id,
                'status' => ReconLine::STATUS_BOOKED,
            ]);

            return $journal;
        });
    }

    /** Discard a write-off while it is still a draft — line reverts to open. */
    public function unbook(ReconLine $line): void
    {
        $journal = $line->bookedJournal()->withoutGlobalScopes()->first();
        abort_if(! $journal, 422, 'Line is not booked.');
        abort_if($journal->status !== 'draft', 422, 'The write-off journal already posted — void it from Journals to release this line.');

        DB::transaction(function () use ($line, $journal) {
            $this->ledger->discardDraft($journal);
            $line->update(['booked_journal_id' => null, 'status' => ReconLine::STATUS_OPEN]);
            $line->syncStatus();
        });
    }

    /**
     * A journal that was voided or discarded releases its recon claims:
     * write-off bookings revert to open, and matches on its lines are
     * freed — but only on OPEN statements so the line can be re-resolved.
     * Confirmed statements keep the trail (a booked line stays booked and
     * points at the voided journal): it is part of the audit record, and
     * reopening it would strand an unresolvable line on a locked statement.
     * Called from JournalController after reverse()/discardDraft() succeeds.
     */
    public function releaseJournal(int $journalId): void
    {
        ReconLine::withoutGlobalScopes()
            ->where('booked_journal_id', $journalId)
            ->whereHas('statement', fn ($q) => $q->where('status', '!=', 'confirmed'))
            ->update([
                'booked_journal_id' => null,
                'status' => ReconLine::STATUS_OPEN,
                'updated_at' => now(),
            ]);

        $journalLineIds = JournalLine::where('journal_id', $journalId)->pluck('id');
        if ($journalLineIds->isEmpty()) {
            return;
        }

        $affected = ReconMatch::withoutGlobalScopes()
            ->whereIn('journal_line_id', $journalLineIds)
            ->whereHas('statementLine.statement', fn ($q) => $q->where('status', '!=', 'confirmed'))
            ->pluck('statement_line_id');
        if ($affected->isEmpty()) {
            return;
        }

        ReconMatch::withoutGlobalScopes()
            ->whereIn('journal_line_id', $journalLineIds)
            ->whereIn('statement_line_id', $affected)
            ->delete();

        ReconLine::withoutGlobalScopes()->whereIn('id', $affected)->get()
            ->each(fn (ReconLine $l) => $l->syncStatus());
    }

    /**
     * QB-style cleared-balance summary: difference = declared closing −
     * (opening + Σ resolved lines) — the statement is done at 0.00.
     * expected_closing is the internal arithmetic check: opening + Σ ALL lines.
     */
    public function summary(ReconStatement $statement, \Illuminate\Support\Collection $lines): array
    {
        $resolved = $lines->filter(fn (ReconLine $l) => $l->isResolved());
        $expected = $statement->expectedClosing();
        $closing = $statement->closing_balance !== null ? (float) $statement->closing_balance : null;

        return [
            'lines' => $lines->count(),
            'resolved' => $resolved->count(),
            'unresolved' => $lines->count() - $resolved->count(),
            'open' => $lines->where('status', ReconLine::STATUS_OPEN)->count(),
            'partial' => $lines->where('status', ReconLine::STATUS_PARTIAL)->count(),
            'matched' => $lines->where('status', ReconLine::STATUS_MATCHED)->count(),
            'booked' => $lines->where('status', ReconLine::STATUS_BOOKED)->count(),
            'expected_closing' => $expected,
            'cleared_amount' => round((float) $resolved->sum(fn ($l) => (float) $l->amount), 4),
            'difference' => $closing !== null
                ? round($closing - ((float) $statement->opening_balance + (float) $resolved->sum(fn ($l) => (float) $l->amount)), 4)
                : null,
            'ties' => $closing !== null && abs($expected - $closing) <= self::TIE_TOLERANCE,
        ];
    }

    /**
     * Posted journal lines on the statement's account + company, on the
     * money-movement side the statement line represents: inflows claim
     * debit lines, outflows claim credit lines. Direction is enforced
     * server-side — a wrong-side line is a 422, not a zero-coverage match
     * that silently blocks the journal line everywhere.
     */
    private function validJournalLineIds(ReconStatement $statement, array $ids, bool $inflow): array
    {
        return JournalLine::query()
            ->join('acc_journals as j', 'j.id', '=', 'acc_journal_lines.journal_id')
            ->where('acc_journal_lines.account_id', $statement->account_id)
            ->where('j.company_id', $statement->company_id)
            ->where('j.status', 'posted')
            ->when($inflow, fn ($q) => $q->where('acc_journal_lines.debit', '>', 0))
            ->when(! $inflow, fn ($q) => $q->where('acc_journal_lines.credit', '>', 0))
            ->whereIn('acc_journal_lines.id', $ids)
            ->pluck('acc_journal_lines.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** The subset of the given journal-line ids on journals in these branches. */
    private function branchScopedIds(array $ids, array $accessible): array
    {
        return JournalLine::query()
            ->join('acc_journals as j', 'j.id', '=', 'acc_journal_lines.journal_id')
            ->whereIn('acc_journal_lines.id', $ids)
            ->whereIn('j.branch_id', $accessible ?: [-1])
            ->pluck('acc_journal_lines.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Insert match rows; the unique index turns races into QueryException. */
    private function attach(ReconLine $line, array $ids, string $type): void
    {
        $now = now();
        try {
            ReconMatch::withoutGlobalScopes()->insert(array_map(fn ($id) => [
                'company_id' => $line->company_id,
                'statement_line_id' => $line->id,
                'journal_line_id' => $id,
                'match_type' => $type,
                'matched_by' => Auth::id(),
                'matched_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ], $ids));
        } catch (\Illuminate\Database\QueryException $e) {
            abort(422, __('A journal line is already matched to a statement line.'));
        }
    }

    private function findSingleCandidate(ReconStatement $statement, ReconLine $line, $usedIds): ?JournalLine
    {
        $amount = (float) $line->amount;
        $isInflow = $amount > 0;
        $target = $line->line_date->getTimestamp();
        $accessible = BranchScope::accessibleIds();

        return JournalLine::query()
            ->select(['acc_journal_lines.*', 'j.entry_date'])
            ->join('acc_journals as j', 'j.id', '=', 'acc_journal_lines.journal_id')
            ->where('j.status', 'posted')
            ->where('j.company_id', $statement->company_id)
            ->where('acc_journal_lines.account_id', $statement->account_id)
            ->when($accessible !== null, fn ($q) => $q->whereIn('j.branch_id', $accessible ?: [-1]))
            ->whereBetween('j.entry_date', [
                $line->line_date->copy()->subDays(self::MATCH_TOLERANCE_DAYS)->toDateString(),
                $line->line_date->copy()->addDays(self::MATCH_TOLERANCE_DAYS)->toDateString(),
            ])
            ->when($isInflow, fn ($q) => $q->whereRaw('ABS(acc_journal_lines.debit - ?) <= ?', [abs($amount), self::AMOUNT_TOLERANCE]))
            ->when(! $isInflow, fn ($q) => $q->whereRaw('ABS(acc_journal_lines.credit - ?) <= ?', [abs($amount), self::AMOUNT_TOLERANCE]))
            ->whereNotIn('acc_journal_lines.id', $usedIds->isEmpty() ? [0] : $usedIds)
            ->get()
            ->sortBy(fn ($l) => abs(strtotime($l->entry_date) - $target))
            ->first();
    }
}
