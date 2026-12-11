<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Exceptions\ClosedAccountingPeriodException;
use Modules\Accounting\Exceptions\InsufficientBalanceException;
use Modules\Accounting\Exceptions\UnbalancedJournalException;
use Modules\Accounting\Exceptions\UnmappedAccountException;
use Modules\Accounting\Models\AccPeriod;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\AccountMapping;
use Modules\Accounting\Models\Journal;
use App\Support\BranchScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Single choke point for all double-entry postings.
 *
 * Entry shape:
 *   [
 *     'company_id' => int,              // defaults to session company
 *     'branch_id'  => ?int,             // defaults to entry branch/session
 *     'entry_date' => 'Y-m-d',          // defaults to today
 *     'reference_number' => ?string,
 *     'source_type' => ?string,         // e.g. 'pos_sale' — enables idempotency
 *     'source_id'   => ?int,
 *     'memo'        => ?string,
 *     'created_by'  => ?int,            // defaults to Auth::id()
 *     'lines' => [
 *        ['account_id' => int, 'debit' => float, 'memo' => ?string],
 *        ['account_key' => 'sale.cash', 'credit' => float], // via acc_account_mappings
 *     ],
 *   ]
 *
 * Posted journals are immutable — corrections happen via reverse()/repost().
 */
class LedgerService
{
    /**
     * Post a balanced journal. If source_type+source_id are provided and a
     * posted journal already exists for that source, it is returned as-is
     * (idempotent — re-saves never double-post).
     *
     * @throws UnbalancedJournalException|ClosedAccountingPeriodException
     */
    public function post(array $entry): Journal
    {
        $companyId = $entry['company_id'] ?? (int) session('current_company_id');
        $entryDate = $entry['entry_date'] ?? now()->toDateString();
        $sourceType = $entry['source_type'] ?? null;
        $sourceId = $entry['source_id'] ?? null;
        // array_key_exists — a caller that RESOLVED branch null (explicit
        // company-level, or a NULL-branch source document) must not silently
        // fall back to the actor's session branch.
        $branchId = array_key_exists('branch_id', $entry)
            ? $entry['branch_id']
            : session('current_branch_id');

        $this->assertPeriodOpen($companyId, $entryDate);

        if ($sourceType && $sourceId) {
            $existing = $this->postedJournalFor($sourceType, $sourceId, $companyId);
            if ($existing) {
                return $existing;
            }
        }

        $lines = $this->normalizeLines($entry['lines'] ?? [], $companyId, $branchId);
        $this->assertBalanced($lines);

        try {
            return DB::transaction(function () use ($entry, $companyId, $entryDate, $sourceType, $sourceId, $lines, $branchId) {
                $journal = Journal::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'journal_no' => Journal::generateJournalNo($companyId),
                'entry_date' => $entryDate,
                'reference_number' => $entry['reference_number'] ?? null,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'client_request_id' => $entry['client_request_id'] ?? null,
                'memo' => $entry['memo'] ?? null,
                'currency_code' => $entry['currency_code'] ?? null,
                'fx_rate' => $entry['fx_rate'] ?? null,
                'foreign_amount' => $entry['foreign_amount'] ?? null,
                'status' => 'posted',
                'created_by' => $entry['created_by'] ?? Auth::id(),
                'posted_at' => now(),
            ]);

            $this->createLines($journal, $lines);
            $this->applyBalances($journal);

            return $journal->load('lines');
        });
        } catch (QueryException $e) {
            // Double-post backstop: the acc_journals_posted_source_unique
            // generated-column index rejects a second POSTED journal for the
            // same (company_id, source_type, source_id). The concurrent
            // winner's row is the correct answer — return it like the
            // pre-transaction idempotency check above would have.
            if ($sourceType && $sourceId && $this->isDuplicateKey($e)) {
                $existing = $this->postedJournalFor($sourceType, $sourceId, $companyId);
                if ($existing) {
                    return $existing;
                }
            }
            throw $e;
        }
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        return $e->getCode() === '23000' || str_contains($e->getMessage(), 'Duplicate entry');
    }

    /**
     * Create a journal in 'draft' status — lines are stored but balances and
     * reports are untouched until approve(). Manual entry paths (journals,
     * transfers, deposits, withdrawals) use this for maker-checker: the
     * creator cannot put money on the books alone.
     */
    public function draft(array $entry): Journal
    {
        $companyId = $entry['company_id'] ?? (int) session('current_company_id');
        $entryDate = $entry['entry_date'] ?? now()->toDateString();
        // See post() — explicit null means company-level, never session.
        $branchId = array_key_exists('branch_id', $entry)
            ? $entry['branch_id']
            : session('current_branch_id');

        $this->assertPeriodOpen($companyId, $entryDate);

        $lines = $this->normalizeLines($entry['lines'] ?? [], $companyId, $branchId);
        $this->assertBalanced($lines);

        return DB::transaction(function () use ($entry, $companyId, $entryDate, $lines, $branchId) {
            $journal = Journal::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'journal_no' => Journal::generateJournalNo($companyId),
                'entry_date' => $entryDate,
                'reference_number' => $entry['reference_number'] ?? null,
                'source_type' => $entry['source_type'] ?? null,
                'source_id' => $entry['source_id'] ?? null,
                'client_request_id' => $entry['client_request_id'] ?? null,
                'memo' => $entry['memo'] ?? null,
                'currency_code' => $entry['currency_code'] ?? null,
                'fx_rate' => $entry['fx_rate'] ?? null,
                'foreign_amount' => $entry['foreign_amount'] ?? null,
                'status' => 'draft',
                'created_by' => $entry['created_by'] ?? Auth::id(),
            ]);

            $this->createLines($journal, $lines);

            return $journal->load('lines');
        });
    }

    /**
     * Approve a draft into 'posted': period must still be open on the
     * journal's own entry date, sufficiency is re-checked (balances may
     * have moved since the draft), and a non-admin approver may not be
     * the maker — that is the whole point of the split.
     */
    public function approve(Journal $journal): Journal
    {
        abort_if($journal->status !== 'draft', 422, 'Only draft journals can be approved.');

        $approverId = Auth::id();
        abort_if(
            $journal->created_by !== null && $journal->created_by === $approverId && ! Auth::user()?->isAdmin(),
            403,
            'The journal creator cannot approve their own entry — a second user must review it.'
        );

        $this->assertPeriodOpen($journal->company_id, $journal->entry_date->toDateString());
        $this->assertJournalBranchAccess($journal);

        return DB::transaction(function () use ($journal, $approverId) {
            $this->assertSufficientBalances(
                $journal->lines->map(fn ($l) => [
                    'account_id' => $l->account_id,
                    'debit' => (float) $l->debit,
                    'credit' => (float) $l->credit,
                ])->all(),
                $journal->company_id
            );

            $this->applyBalances($journal);

            $journal->update([
                'status' => 'posted',
                'approved_by' => $approverId,
                'approved_at' => now(),
                'posted_at' => now(),
            ]);

            return $journal->load('lines');
        });
    }

    /** Hard-delete a draft — it never touched balances or reports. */
    public function discardDraft(Journal $journal): void
    {
        abort_if($journal->status !== 'draft', 422, 'Only draft journals can be discarded.');

        $this->assertJournalBranchAccess($journal);

        $journal->delete(); // lines cascade
    }

    /**
     * Restricted users may only approve/discard drafts inside their assigned
     * branches; company-level (NULL branch) journals need unrestricted access.
     */
    private function assertJournalBranchAccess(Journal $journal): void
    {
        $accessible = BranchScope::accessibleIds();
        abort_unless(
            $accessible === null
                || ($journal->branch_id !== null && in_array((int) $journal->branch_id, $accessible, true)),
            403,
            'This journal is outside your assigned branches.'
        );
    }

    /**
     * Void a posted journal by posting its mirror image. The original is
     * marked 'voided' and linked to the reversal.
     */
    public function reverse(Journal $journal, ?string $memo = null): Journal
    {
        abort_if($journal->status !== 'posted', 422, 'Only posted journals can be voided.');

        // Same gate as approve/discard: restricted users only touch journals
        // inside their branches, and never company-level (NULL) ones.
        $this->assertJournalBranchAccess($journal);

        $lines = $journal->lines->map(fn ($l) => [
            'account_id' => $l->account_id,
            'debit' => (float) $l->credit,
            'credit' => (float) $l->debit,
            'memo' => $l->memo,
        ])->all();

        // Two period gates: the ORIGINAL journal's period must be open —
        // reports count 'posted' + 'voided' lines so the original keeps
        // contributing to its own period and only the reversal moves, but
        // policy still forbids touching entries inside a closed period
        // (reopen it first) — and today's period must be open since that
        // is where the reversal lands.
        $this->assertPeriodOpen($journal->company_id, $journal->entry_date->toDateString());
        $this->assertPeriodOpen($journal->company_id, now()->toDateString());

        return DB::transaction(function () use ($journal, $lines, $memo) {
            $reversal = Journal::withoutGlobalScopes()->create([
                'company_id' => $journal->company_id,
                'branch_id' => $journal->branch_id,
                'journal_no' => Journal::generateJournalNo($journal->company_id),
                'entry_date' => now()->toDateString(),
                'reference_number' => $journal->reference_number,
                'source_type' => 'journal_reversal',
                'source_id' => $journal->id,
                'memo' => $memo ?? ('Reversal of ' . $journal->journal_no),
                'status' => 'posted',
                'created_by' => Auth::id(),
                'posted_at' => now(),
            ]);

            $this->createLines($reversal, $lines);
            $this->applyBalances($reversal);

            $journal->update([
                'status' => 'voided',
                'reversed_by_journal_id' => $reversal->id,
            ]);

            return $reversal->load('lines');
        });
    }

    /**
     * Void any posted journal for the source (mirror reversal — the entry
     * stays on the books as evidence), then post the new entry. Used when an
     * operational document (e.g. a completed sale) is edited. The void and
     * the replacement post run in ONE transaction so a failed re-post never
     * leaves the ledger without the original entry, and the superseded
     * figures remain auditable forever — no journal is ever deleted after
     * posting.
     */
    public function repost(array $entry): Journal
    {
        $companyId = $entry['company_id'] ?? (int) session('current_company_id');
        $sourceType = $entry['source_type'] ?? null;
        $sourceId = $entry['source_id'] ?? null;

        return DB::transaction(function () use ($entry, $companyId, $sourceType, $sourceId) {
            if ($sourceType && $sourceId) {
                $existing = $this->postedJournalFor($sourceType, $sourceId, $companyId);
                if ($existing) {
                    $this->reverse($existing, 'Superseded by updated ' . $sourceType . ' #' . $sourceId);

                    \App\Models\HRMbot\AuditLog::create([
                        'company_id' => $existing->company_id,
                        'branch_id' => $existing->branch_id,
                        'user_id' => Auth::id(),
                        'module' => 'accounting',
                        'action' => 'journal_superseded',
                        'subject_type' => Journal::class,
                        'subject_id' => $existing->id,
                        'subject_name' => $existing->journal_no,
                        'description' => "Journal {$existing->journal_no} voided — superseded by updated {$sourceType} #{$sourceId}",
                        'old_values' => [
                            'lines' => $existing->lines->map(fn ($l) => [
                                'account_id' => $l->account_id,
                                'debit' => (float) $l->debit,
                                'credit' => (float) $l->credit,
                            ])->all(),
                        ],
                        'ip_address' => request()?->ip(),
                        'user_agent' => request()?->userAgent(),
                    ]);
                }
            }

            return $this->post($entry);
        });
    }

    /**
     * Guard used by manual entry paths (journals, fund transfers): no line may
     * drive an account's balance below zero on its normal side. Net movement is
     * aggregated per account before checking, so multiple lines touching the
     * same account are evaluated together.
     *
     * Not applied inside post()/reverse() — automated postings and reversals
     * must never be blocked (a reversal is the correction path).
     *
     * @throws InsufficientBalanceException
     */
    public function assertSufficientBalances(array $lines, int $companyId): void
    {
        $netByAccount = [];
        foreach ($lines as $line) {
            $id = (int) ($line['account_id'] ?? 0);
            if (!$id) {
                continue;
            }
            $netByAccount[$id] = ($netByAccount[$id] ?? 0.0)
                + (float) ($line['debit'] ?? 0)
                - (float) ($line['credit'] ?? 0);
        }

        if (empty($netByAccount)) {
            return;
        }

        // lockForUpdate serializes concurrent manual postings against the same
        // accounts when called inside a transaction — the check can't be
        // raced by a second request spending the same balance.
        $accounts = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', array_keys($netByAccount))
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($netByAccount as $accountId => $drNet) {
            $account = $accounts->get($accountId);
            if (!$account) {
                continue;
            }

            $newBalance = $account->isDebitNormal()
                ? (float) $account->current_balance + $drNet
                : (float) $account->current_balance - $drNet;

            if ($newBalance < -0.0001) {
                throw new InsufficientBalanceException(
                    __('Insufficient balance on :acct :name (available :bal) — this entry would take it below zero.', [
                        'acct' => $account->account_number, 'name' => $account->name,
                        'bal' => number_format((float) $account->current_balance, 4),
                    ])
                );
            }
        }
    }

    /**
     * Resolve a mapping key to an account: branch-specific override first,
     * then company-level default.
     *
     * @throws UnmappedAccountException
     */
    public function resolveAccountId(string $key, int $companyId, ?int $branchId = null): int
    {
        $query = AccountMapping::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('key', $key);

        $mapping = (clone $query)->where('branch_id', $branchId)->first()
            ?? (clone $query)->whereNull('branch_id')->first();

        if (!$mapping) {
            throw new UnmappedAccountException(__("No account mapped for ':key' (company :company).", ['key' => $key, 'company' => $companyId]));
        }

        return $mapping->account_id;
    }

    // ── internals ────────────────────────────────────────────────────────

    private function postedJournalFor(string $sourceType, int $sourceId, int $companyId): ?Journal
    {
        return Journal::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('status', 'posted')
            ->with('lines')
            ->first();
    }

    /**
     * Normalize each line to ['account_id', 'debit', 'credit', 'memo'].
     * 'account_key' lines resolve through acc_account_mappings. Unmapped keys
     * throw UnmappedAccountException so the caller (PostingService::safely)
     * flags the gap in acc_posting_failures instead of silently misbooking —
     * EXCEPT tender.* keys, which deliberately park in the company Suspense
     * account: unlinked payments land there by design and are reclassified
     * via payment-accounts/link (the unlinked() screen lists posted
     * suspense journals for that purpose).
     */
    private function normalizeLines(array $lines, int $companyId, ?int $branchId): array
    {
        $normalized = [];

        foreach ($lines as $line) {
            $accountId = $line['account_id'] ?? null;

            if (!$accountId && isset($line['account_key'])) {
                try {
                    $accountId = $this->resolveAccountId($line['account_key'], $companyId, $branchId);
                } catch (UnmappedAccountException $e) {
                    if (! str_starts_with((string) $line['account_key'], 'tender.')) {
                        throw $e;
                    }
                    Log::warning('LedgerService: unmapped tender key, posting to suspense', [
                        'key' => $line['account_key'],
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                    ]);
                    $accountId = $this->suspenseAccountId($companyId);
                }
            }

            if (!$accountId) {
                throw new UnbalancedJournalException(__('Journal line is missing account_id/account_key.'));
            }

            $debit = round((float) ($line['debit'] ?? 0), 4);
            $credit = round((float) ($line['credit'] ?? 0), 4);

            if ($debit < 0 || $credit < 0 || ($debit > 0 && $credit > 0) || ($debit == 0 && $credit == 0)) {
                throw new UnbalancedJournalException(__('Each journal line must carry exactly one positive debit or credit.'));
            }

            $normalized[] = [
                'account_id' => $accountId,
                'debit' => $debit,
                'credit' => $credit,
                'memo' => $line['memo'] ?? null,
            ];
        }

        if (count($normalized) < 2) {
            throw new UnbalancedJournalException(__('A journal requires at least two lines.'));
        }

        return $normalized;
    }

    private function assertBalanced(array $lines): void
    {
        $debits = array_sum(array_column($lines, 'debit'));
        $credits = array_sum(array_column($lines, 'credit'));

        if (bccomp((string) $debits, (string) $credits, 4) !== 0) {
            throw new UnbalancedJournalException(__('Unbalanced entry: debits :debits != credits :credits.', ['debits' => $debits, 'credits' => $credits]));
        }
    }

    private function assertPeriodOpen(int $companyId, string $entryDate): void
    {
        // A period stays closed until explicitly reopened — closed_at is
        // never cleared, so the check compares it against reopened_at.
        $closed = AccPeriod::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('year', (int) substr($entryDate, 0, 4))
            ->where('month', (int) substr($entryDate, 5, 2))
            ->whereNotNull('closed_at')
            ->where(fn ($q) => $q->whereNull('reopened_at')
                ->orWhereColumn('closed_at', '>', 'reopened_at'))
            ->exists();

        if ($closed) {
            throw new ClosedAccountingPeriodException(__('The accounting period for :date is closed.', ['date' => $entryDate]));
        }
    }

    private function suspenseAccountId(int $companyId): int
    {
        $account = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('account_sub_type', 'suspense')
            ->first();

        if (!$account) {
            throw new UnmappedAccountException(__('No suspense account found — run AccountingSeeder.'));
        }

        return $account->id;
    }

    /**
     * Insert journal lines with account ownership validation. This does NOT
     * touch acc_accounts.current_balance — draft journals hold lines that
     * must not move money until approved. Balance effects are applied
     * separately via applyBalances() at posting time.
     */
    private function createLines(Journal $journal, array $lines): void
    {
        $accounts = Account::withoutGlobalScopes()
            ->whereIn('id', array_column($lines, 'account_id'))
            ->get()
            ->keyBy('id');

        foreach ($lines as $line) {
            $account = $accounts->get($line['account_id']);
            abort_unless($account, 422, "Account {$line['account_id']} not found.");
            abort_unless($account->company_id === $journal->company_id, 422, "Account {$account->id} belongs to another company.");
            // A journal may only move accounts that live at its own branch
            // or are company-level — a branch-A draft must never debit a
            // branch-B till, whatever the caller validated.
            abort_unless(
                $account->branch_id === null
                    || $journal->branch_id === null
                    || (int) $account->branch_id === (int) $journal->branch_id,
                422,
                "Account {$account->account_number} belongs to a different branch than this journal."
            );

            $journal->lines()->create([
                'account_id' => $account->id,
                'debit' => $line['debit'],
                'credit' => $line['credit'],
                'memo' => $line['memo'],
            ]);
        }
    }

    /**
     * Apply a journal's lines to denormalized acc_accounts.current_balance
     * (positive = account's normal side). Called at posting/approval;
     * reversals mirror the debit/credit columns, so direction is always +1.
     */
    private function applyBalances(Journal $journal): void
    {
        $accounts = Account::withoutGlobalScopes()
            ->whereIn('id', $journal->lines->pluck('account_id'))
            ->get()
            ->keyBy('id');

        foreach ($journal->lines as $line) {
            $account = $accounts->get($line->account_id);
            if (! $account) {
                continue;
            }

            $net = (float) $line->debit - (float) $line->credit;
            $delta = $account->isDebitNormal() ? $net : -$net;

            Account::withoutGlobalScopes()
                ->where('id', $account->id)
                ->increment('current_balance', $delta);
        }
    }

    /**
     * Reconcile denormalized acc_accounts.current_balance against the
     * source of truth — the sum of journal lines on 'posted' AND 'voided'
     * journals, normalized to each account's debit/credit side. A voided
     * original still counts because its posted mirror reversal does too —
     * the pair nets to zero exactly the way applyBalances maintains
     * current_balance. Drafts never apply balances, so they stay excluded.
     *
     * @return list<array{account_id:int, account_number:string, name:string,
     *   expected:float, actual:float, drift:float}> rows where
     *   |actual − expected| exceeds the 4-decimal tolerance, ordered by
     *   |drift| descending.
     */
    public function verifyBalances(int $companyId, float $tolerance = 0.0001): array
    {
        // Σ debit/credit per account across 'posted' AND 'voided' journals —
        // a voided original is always paired with a posted mirror reversal,
        // so counting only 'posted' would leave the reversal one-sided.
        $sums = DB::table('acc_journal_lines as l')
            ->join('acc_journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.company_id', $companyId)
            ->whereIn('j.status', ['posted', 'voided'])
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id, COALESCE(SUM(l.debit),0) as debits, COALESCE(SUM(l.credit),0) as credits')
            ->get()
            ->keyBy('account_id');

        $accounts = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->get(['id', 'account_number', 'name', 'account_type', 'current_balance']);

        $drift = [];
        foreach ($accounts as $account) {
            $row = $sums->get($account->id);
            $debits = (float) ($row->debits ?? 0);
            $credits = (float) ($row->credits ?? 0);
            $net = $debits - $credits;
            $expected = $account->isDebitNormal() ? $net : -$net;
            $actual = (float) $account->current_balance;
            $delta = round($actual - $expected, 4);

            if (abs($delta) > $tolerance) {
                $drift[] = [
                    'account_id' => $account->id,
                    'account_number' => $account->account_number,
                    'name' => $account->name,
                    'expected' => round($expected, 4),
                    'actual' => round($actual, 4),
                    'drift' => $delta,
                ];
            }
        }

        usort($drift, fn ($a, $b) => abs($b['drift']) <=> abs($a['drift']));

        return $drift;
    }

    /**
     * Write the verified expected balance back to current_balance for every
     * drifted account. Returns the rows verifyBalances produced — callers
     * audit the correction themselves.
     */
    public function repairBalances(int $companyId): array
    {
        $drift = $this->verifyBalances($companyId);

        DB::transaction(function () use ($drift) {
            foreach ($drift as $row) {
                Account::withoutGlobalScopes()
                    ->where('id', $row['account_id'])
                    ->update(['current_balance' => $row['expected']]);
            }
        });

        return $drift;
    }
}
