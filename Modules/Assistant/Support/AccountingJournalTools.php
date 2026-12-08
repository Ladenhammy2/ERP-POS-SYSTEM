<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\LedgerService;

/**
 * Accounting → Journals — the core daily workflow, replayed through the
 * real JournalController so validation, branch write-scoping, period
 * gates, sufficiency checks, maker-checker, audit writes and
 * reconciliation-claim release are all the page's own.
 *
 * Lifecycle semantics the model must explain correctly:
 *   - create_journal lands as a DRAFT — it moves NO money until a second
 *     user approves it (LedgerService::approve refuses the creator for
 *     non-admins). Say so in every create preview.
 *   - approve_journal posts the draft — this is when balances and
 *     reports move. Period open on the entry date, branch access and
 *     balance sufficiency are all re-checked at this point.
 *   - void_journal is the ONLY correction path for a posted journal —
 *     it posts a mirror reversal today; the original stays on record as
 *     voided. A reason (≥5 chars) is required and audited.
 *   - delete_journal discards a DRAFT outright — posted journals are
 *     immutable and must be voided instead.
 *   - post_opening_balances posts the go-live journal — each balance
 *     lands on its account's normal side, offset against Opening
 *     Balance Equity, and REPLACES the previous opening journal.
 *
 * English contract: status/source codes (draft, manual_journal,
 * journal_reversal) are translated via posLabel/accSourceLabel; no
 * acc_* table names, source_type keys or enum words reach the user.
 */
trait AccountingJournalTools
{
    private const ACCOUNTING_JOURNAL_TOOLS = [
        'get_journal' => [
            'description' => 'Accounting → Journals: the full journal card — date, reference, memo, who created it, its state (draft / posted / voided with the reversal that voided it), foreign-currency capture when present, and every debit/credit line with the account and per-line note. Look up by journal number (JRN-…) or reference. Requires journals.view.',
            'parameters' => [
                'journal' => ['type' => 'string', 'required' => true, 'description' => 'Journal number (JRN-2026-00012) or reference number'],
            ],
            'permission' => 'journals.view', 'module' => 'Accounting', 'handler' => 't_get_journal',
        ],
        'create_journal' => [
            'description' => 'Accounting → Journals: create a manual journal entry — the whole New Journal form. Lines are required (at least 2): each line needs an account (name or number) and exactly one of debit or credit, plus an optional line note; total debits must equal total credits. Optional: entry_date (default today, never a future date), reference, memo, location ("head office" = company-level), and the foreign-currency block (currency_code + fx_rate + foreign_amount) when the underlying document was in another currency. IMPORTANT: the entry is saved as a DRAFT — it moves no money until a DIFFERENT user approves it (maker-checker); the preview says so. First call previews the resolved lines and issues a one-time confirm_token — show it, wait for explicit confirmation, then resubmit the SAME arguments plus confirm_token. Requires journals.create.',
            'parameters' => [
                'lines' => ['type' => 'array', 'required' => true, 'description' => 'Each line: account (name or number), debit OR credit (positive, exactly one), optional memo — e.g. [{"account":"5200","debit":100},{"account":"1010","credit":100}]'],
                'entry_date' => ['type' => 'string', 'description' => 'Y-m-d — defaults today; cannot be a future date or inside a closed period'],
                'reference' => ['type' => 'string', 'description' => 'External reference — cheque no, invoice no, ticket ref'],
                'memo' => ['type' => 'string', 'description' => 'What this entry is for'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level (default: your working branch)'],
                'currency_code' => ['type' => 'string', 'description' => '3-letter code (e.g. EUR) — only when the original document was in a foreign currency'],
                'fx_rate' => ['type' => 'number', 'description' => 'Required with currency_code — base = foreign × rate'],
                'foreign_amount' => ['type' => 'number', 'description' => 'Required with currency_code'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'journals.create', 'module' => 'Accounting', 'handler' => 't_create_journal',
        ],
        'approve_journal' => [
            'description' => 'Accounting → Journals: approve a draft journal — this is the moment it posts to the ledger and moves balances/reports. A second person must approve: the creator cannot approve their own entry unless they are an administrator. First call previews the draft and issues a one-time confirm_token; wait for explicit user confirmation. Requires journals.approve.',
            'parameters' => [
                'journal' => ['type' => 'string', 'required' => true, 'description' => 'Journal number (JRN-…) or reference'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'journals.approve', 'module' => 'Accounting', 'handler' => 't_approve_journal',
        ],
        'void_journal' => [
            'description' => 'Accounting → Journals: void a POSTED journal — posted entries are immutable, so voiding posts a mirror reversal dated today and marks the original voided (it stays on record). Reason is required (at least 5 characters) and audited. First call previews and issues a one-time confirm_token; wait for explicit user confirmation. Requires journals.void.',
            'parameters' => [
                'journal' => ['type' => 'string', 'required' => true, 'description' => 'Journal number (JRN-…) or reference'],
                'reason' => ['type' => 'string', 'required' => true, 'description' => 'Why it is being voided (≥5 chars)'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'journals.void', 'module' => 'Accounting', 'handler' => 't_void_journal',
        ],
        'delete_journal' => [
            'description' => 'Accounting → Journals: discard a DRAFT journal permanently — it never touched balances, so deleting leaves nothing behind. Posted journals cannot be deleted; void them instead. First call previews and issues a one-time confirm_token; wait for explicit user confirmation. Requires journals.create.',
            'parameters' => [
                'journal' => ['type' => 'string', 'required' => true, 'description' => 'Journal number (JRN-…) or reference'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'journals.create', 'module' => 'Accounting', 'handler' => 't_delete_journal',
        ],
        'post_opening_balances' => [
            'description' => 'Accounting → Journals: post the go-live opening balances — the Opening Balances form. balances: each entry needs an account (name or number) and amount (its natural balance — assets/expenses debit, liabilities/equity/income credit; the side is automatic). The difference is offset to Opening Balance Equity so the journal always balances. Each post ADDS a new opening journal — previous ones stay untouched — but an account can only be opened once: submitting one that already has a posted opening balance is rejected (adjust it with create_journal instead). Optional: entry_date, memo, location. First call previews the full journal (including the offset line) and issues a one-time confirm_token; wait for explicit user confirmation. Requires accounts.manage.',
            'parameters' => [
                'balances' => ['type' => 'array', 'required' => true, 'description' => 'Each: account (name or number) + amount (positive) — e.g. [{"account":"1010","amount":5000},{"account":"2100","amount":3000}]'],
                'entry_date' => ['type' => 'string', 'required' => true, 'description' => 'Y-m-d — the go-live date'],
                'memo' => ['type' => 'string', 'description' => 'Optional note (default "Opening balances")'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'accounts.manage', 'module' => 'Accounting', 'handler' => 't_opening_balances',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_get_journal(array $a): array
    {
        $journal = $this->accJournalResolve($a);
        if (is_array($journal)) {
            return $journal;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\JournalController::class)
            ->show($journal->fresh()));
        if (is_array($res)) {
            return $res;
        }
        return $this->accJournalCard($res->getData(true)['data']);
    }

    // =====================================================================
    // Writes — preview → one-time confirm_token → replay the controller
    // =====================================================================

    private function t_create_journal(array $a, $user): array
    {
        [$params, $err] = $this->accJournalParams($a);
        if ($err) {
            return $err;
        }

        if (! self::confirmTokenValid($a, 'create_journal', $this->accJournalScope($params), $user)) {
            // Replay args stay in TOOL shape (account names) — resubmission
            // re-runs the resolver; the carried client_request_id keeps the
            // idempotency key stable across the round trip.
            $replay = \Illuminate\Support\Arr::only($a, [
                'lines', 'entry_date', 'reference', 'memo', 'location',
                'currency_code', 'fx_rate', 'foreign_amount',
            ]) + ['client_request_id' => $params['client_request_id']];
            return $this->accJournalPreview($user, 'create_journal', $this->accJournalScope($params), $replay, function () use ($params) {
                $dr = collect($params['lines'])->sum('debit');
                $cr = collect($params['lines'])->sum('credit');
                $sufficient = $this->accSufficiencyNote($params['lines']);

                return 'About to save journal (draft — it posts only after a second user approves it): '
                    . count($params['lines']) . ' lines, debits ' . number_format($dr, 2)
                    . ' = credits ' . number_format($cr, 2)
                    . ' on ' . $params['entry_date']
                    . (! empty($params['memo']) ? " — \"{$params['memo']}\"" : '')
                    . $sufficient . '.';
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\JournalController::class)
            ->store(Request::create('/accounting/api/journals', 'POST', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $j = $body['data'];
        $dup = ! empty($body['deduplicated']);

        return $this->accJournalCard($j, ($dup ? 'Already saved as draft' : 'Saved as draft')
            . " {$j['journal_no']} — nothing posted yet; a second user must approve it before it moves money.");
    }

    private function t_approve_journal(array $a, $user): array
    {
        $journal = $this->accJournalResolve($a);
        if (is_array($journal)) {
            return $journal;
        }
        $journal = $journal->fresh()->loadMissing(['lines.account:id,account_number,name', 'creator:id,name']);

        if (! self::confirmTokenValid($a, 'approve_journal', (string) $journal->id, $user)) {
            if ($journal->status !== 'draft') {
                return ['summary' => "{$journal->journal_no} is {$this->posLabel($journal->status)} — only drafts can be approved."];
            }
            $sod = (int) $journal->created_by === (int) $user->id && ! $user->isAdmin()
                ? ' WARNING: you created this entry — the maker-checker rule means a different user must approve it; confirming will be refused.'
                : '';
            return $this->accJournalPreview($user, 'approve_journal', (string) $journal->id, ['journal' => $journal->journal_no], function () use ($journal, $sod) {
                return 'About to approve draft ' . $journal->journal_no . ' — total '
                    . number_format((float) $journal->lines->sum('debit'), 2)
                    . ', dated ' . $journal->entry_date->toDateString()
                    . ($journal->creator ? ", created by {$journal->creator->name}" : '')
                    . '. Approving posts it to the ledger — balances and reports move immediately.' . $sod;
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\JournalController::class)
            ->approve($journal));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);

        return $this->accJournalCard($body['data'], "Approved and posted {$journal->journal_no} — the ledger just moved.");
    }

    private function t_void_journal(array $a, $user): array
    {
        $reason = trim((string) ($a['reason'] ?? ''));
        if (mb_strlen($reason) < 5) {
            return ['summary' => 'A reason of at least 5 characters is required to void a journal — it is written to the audit trail.'];
        }
        $journal = $this->accJournalResolve($a);
        if (is_array($journal)) {
            return $journal;
        }
        $journal = $journal->fresh()->loadMissing(['lines.account:id,account_number,name']);

        if (! self::confirmTokenValid($a, 'void_journal', (string) $journal->id . ':' . $reason, $user)) {
            if ($journal->status !== 'posted') {
                return ['summary' => "{$journal->journal_no} is {$this->posLabel($journal->status)} — only posted journals can be voided"
                    . ($journal->status === 'draft' ? ' (a draft is discarded with delete_journal instead)' : '') . '.'];
            }
            return $this->accJournalPreview($user, 'void_journal', (string) $journal->id . ':' . $reason, ['journal' => $journal->journal_no, 'reason' => $reason], function () use ($journal, $reason) {
                return 'About to void ' . $journal->journal_no . ' (total '
                    . number_format((float) $journal->lines->sum('debit'), 2) . ')'
                    . " — reason \"{$reason}\". A mirror reversal posts TODAY and the original is marked voided"
                    . ' — it stays on record; the pair cancels out in every report.';
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\JournalController::class)
            ->void(Request::create("/accounting/api/journals/{$journal->id}/void", 'POST', ['reason' => $reason]), $journal));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rev = $body['data']['reversal_journal']['journal_no'] ?? null;

        return $this->accJournalCard($body['data'], "Voided {$journal->journal_no}"
            . ($rev ? " — reversal {$rev} posted today" : '') . '.');
    }

    private function t_delete_journal(array $a, $user): array
    {
        $journal = $this->accJournalResolve($a);
        if (is_array($journal)) {
            return $journal;
        }
        $journal = $journal->fresh()->loadMissing('lines.account:id,account_number,name');

        if (! self::confirmTokenValid($a, 'delete_journal', (string) $journal->id, $user)) {
            if ($journal->status !== 'draft') {
                return ['summary' => "{$journal->journal_no} is {$this->posLabel($journal->status)} — posted journals are immutable; void_journal is the correction path."];
            }
            return $this->accJournalPreview($user, 'delete_journal', (string) $journal->id, ['journal' => $journal->journal_no], function () use ($journal) {
                return 'About to discard draft ' . $journal->journal_no . ' (total '
                    . number_format((float) $journal->lines->sum('debit'), 2)
                    . ') — it never touched balances, so deleting leaves nothing behind. This cannot be undone.';
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\JournalController::class)
            ->destroy($journal));
        if (is_array($res)) {
            return $res;
        }

        return ['summary' => "Draft {$journal->journal_no} discarded."];
    }

    private function t_opening_balances(array $a, $user): array
    {
        [$pack, $err] = $this->accOpeningParams($a);
        if ($err) {
            return $err;
        }
        [$params] = $pack;

        if (! self::confirmTokenValid($a, 'post_opening_balances', md5(json_encode($params)), $user)) {
            return $this->accOpeningPreview($user, $pack);
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\JournalController::class)
            ->openingBalances(Request::create('/accounting/api/journals/opening-balances', 'POST', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $j = $body['data'];

        return $this->accJournalCard($j, "Opening balances posted as {$j['journal_no']} — balances moved onto the books immediately.");
    }

    // =====================================================================
    // Param building + resolution
    // =====================================================================

    /**
     * Assistant args → the store() payload. Account refs resolve to ids
     * here so misses are friendly; the controller re-validates anyway.
     * A stable client_request_id is minted once at preview and rides the
     * replay — the confirm resubmit can never double-book.
     */
    private function accJournalParams(array $a): array
    {
        $rawLines = $a['lines'] ?? null;
        if (! is_array($rawLines) || count($rawLines) < 2) {
            return [null, ['summary' => 'A journal needs at least two lines — e.g. lines=[{"account":"Rent Expense","debit":500},{"account":"Cash on Hand","credit":500}].']];
        }

        $lines = [];
        $debits = 0.0;
        $credits = 0.0;
        foreach (array_values($rawLines) as $i => $line) {
            $n = $i + 1;
            if (! is_array($line)) {
                return [null, ['summary' => "Line {$n} is malformed — each line needs an account and a debit or credit amount."]];
            }
            $ref = trim((string) ($line['account'] ?? ''));
            if ($ref === '') {
                return [null, ['summary' => "Line {$n} has no account — give me a name or number."]];
            }
            $acc = $this->accAccountResolve($ref);
            if (is_array($acc)) {
                return [null, $acc];
            }
            if (str_ends_with((string) $acc->account_sub_type, '_group')) {
                return [null, ['summary' => "Line {$n}: {$acc->account_number} {$acc->name} is a group header — journals post to leaf accounts only."]];
            }
            $debit = (float) ($line['debit'] ?? 0);
            $credit = (float) ($line['credit'] ?? 0);
            if ($debit <= 0 && $credit <= 0) {
                return [null, ['summary' => "Line {$n} ({$acc->account_number} {$acc->name}) needs a positive debit OR credit."]];
            }
            if ($debit > 0 && $credit > 0) {
                return [null, ['summary' => "Line {$n} ({$acc->account_number} {$acc->name}) has both a debit and a credit — a line carries exactly one side."]];
            }
            $lines[] = ['account_id' => $acc->id]
                + ($debit > 0 ? ['debit' => $debit] : ['credit' => $credit])
                + (isset($line['memo']) && trim((string) $line['memo']) !== '' ? ['memo' => trim((string) $line['memo'])] : []);
            $debits += $debit;
            $credits += $credit;
        }

        if (abs($debits - $credits) > 0.0001) {
            return [null, ['summary' => 'The entry is not balanced — debits ' . number_format($debits, 2)
                . ' vs credits ' . number_format($credits, 2)
                . '. Fix the lines so both sides total ' . number_format(max($debits, $credits), 2) . '.']];
        }

        $entryDate = trim((string) ($a['entry_date'] ?? ''));
        $params = ['entry_date' => $entryDate !== '' ? $entryDate : now()->toDateString(), 'lines' => $lines];
        foreach (['reference' => 'reference_number', 'memo' => 'memo', 'currency_code' => 'currency_code',
                     'fx_rate' => 'fx_rate', 'foreign_amount' => 'foreign_amount'] as $arg => $key) {
            if (isset($a[$arg]) && $a[$arg] !== '') {
                $params[$key] = $a[$arg];
            }
        }
        // A stable idempotent key for the whole preview→confirm round trip —
        // replay args carry it back, so a retried confirm hits
        // Idempotent::existing and returns the SAME draft instead of
        // booking a second one.
        $params['client_request_id'] = $a['client_request_id'] ?? 'assist-jrn-' . \Illuminate\Support\Str::uuid()->toString();

        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        return [$params, null];
    }

    private function accJournalScope(array $params): string
    {
        return md5(json_encode(\Illuminate\Support\Arr::except($params, ['client_request_id'])));
    }

    /** Opening-balance args → the controller payload + a resolved view for the preview. */
    private function accOpeningParams(array $a): array
    {
        $raw = $a['balances'] ?? null;
        if (! is_array($raw) || $raw === []) {
            return [null, ['summary' => 'Give me the opening balances — balances=[{"account":"Cash on Hand","amount":5000}, …].']];
        }
        $entryDate = trim((string) ($a['entry_date'] ?? ''));
        if ($entryDate === '') {
            return [null, ['summary' => 'Opening balances need the go-live date — entry_date in Y-m-d.']];
        }

        $rows = [];
        foreach (array_values($raw) as $i => $row) {
            $n = $i + 1;
            $ref = trim((string) ($row['account'] ?? ''));
            $amount = (float) ($row['amount'] ?? 0);
            if ($ref === '') {
                return [null, ['summary' => "Balance {$n} has no account."]];
            }
            if ($amount <= 0) {
                return [null, ['summary' => "Balance {$n} needs a positive amount (zero rows are skipped by the form anyway — give me real figures)."]];
            }
            $acc = $this->accAccountResolve($ref);
            if (is_array($acc)) {
                return [null, $acc];
            }
            $rows[] = ['account_id' => $acc->id, 'amount' => $amount, '_account' => $acc];
        }

        $params = ['entry_date' => $entryDate,
            'balances' => array_map(fn ($r) => \Illuminate\Support\Arr::except($r, ['_account']), $rows)];
        if (! empty($a['memo'])) {
            $params['memo'] = trim((string) $a['memo']);
        }
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        return [[$params, $rows], null];
    }

    /** Journal number/reference/id → company-scoped Journal; error array on miss/ambiguous. */
    private function accJournalResolve(array $a): Journal|array
    {
        $ref = trim((string) ($a['journal'] ?? $a['journal_no'] ?? $a['reference'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Which journal? Give me a number (JRN-…) or a reference.'];
        }
        $exact = Journal::query()->where('journal_no', $ref)->first();
        if ($exact) {
            return $exact;
        }
        if (ctype_digit($ref) && ($byId = Journal::find((int) $ref))) {
            return $byId;
        }
        $like = Journal::query()
            ->where(fn ($w) => $w->where('journal_no', 'like', "%{$ref}%")->orWhere('reference_number', 'like', "%{$ref}%"))
            ->orderByDesc('entry_date')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => ['summary' => "No journal matching '{$ref}' — account_journals lists recent entries."],
            $like->count() === 1 => $like->first(),
            default => ['summary' => "Several journals match '{$ref}': "
                . $like->map(fn ($j) => "{$j->journal_no} ({$this->posLabel($j->status)})")->implode(', ') . ' — which one?'],
        };
    }

    // =====================================================================
    // Presentation
    // =====================================================================

    /** Shared journal card — status/source/creator in English, lines table. */
    private function accJournalCard(array $j, string $lead = ''): array
    {
        $lines = collect($j['lines'] ?? [])->map(fn ($l) => [
            'account' => isset($l['account'])
                ? trim("{$l['account']['account_number']} {$l['account']['name']}")
                : '—',
            'debit' => (float) ($l['debit'] ?? 0),
            'credit' => (float) ($l['credit'] ?? 0),
            'note' => $l['memo'] ?? '',
        ])->all();
        $dr = collect($lines)->sum('debit');

        $status = $this->posLabel($j['status'] ?? '');
        $revNo = $j['reversal_journal']['journal_no'] ?? null;
        $bits = [
            'journal' => $j['journal_no'] ?? '—',
            'date' => isset($j['entry_date']) ? substr((string) $j['entry_date'], 0, 10) : '—',
            'state' => $status,
            'source' => $this->accSourceLabel($j['source_type'] ?? null),
            'reference' => $j['reference_number'] ?: '—',
            'memo' => $j['memo'] ?: '—',
            'creator' => $j['creator']['name'] ?? '—',
            'total' => $dr,
        ];
        if ($revNo) {
            $bits['reversal'] = $revNo;
        }
        if (! empty($j['currency_code'])) {
            $bits['foreign_currency'] = trim(($j['foreign_amount'] ?? '?') . ' ' . $j['currency_code']
                . ' @ ' . ($j['fx_rate'] ?? '?'));
        }

        $summary = ($lead !== '' ? $lead . ' ' : '')
            . ($j['journal_no'] ?? 'Journal') . ' — ' . $status
            . ', ' . $this->accSourceLabel($j['source_type'] ?? null)
            . ', dated ' . $bits['date'] . ', total ' . number_format($dr, 2)
            . (count($lines) ? ' across ' . count($lines) . ' lines.' : '.');

        return [
            'summary' => $summary,
            'table' => self::tbl([
                $this->col('account', 'Account'), $this->col('debit', 'Debit', 'currency'),
                $this->col('credit', 'Credit', 'currency'), $this->col('note', 'Note'),
            ], $lines),
            'data' => $bits + ['lines' => $lines],
        ];
    }

    /**
     * Preview + one-time token + cached replay args — the shared write
     * pattern. $target is the SAME string the handler will pass to
     * confirmTokenValid on the resubmit (journal id, id:reason or the
     * payload hash), so the token can never be replayed against a
     * different target.
     */
    private function accJournalPreview($user, string $tool, string $target, array $replayArgs, callable $describe, ?array $displayArgs = null): array
    {
        $token = self::issueConfirmToken($tool, $target, $user);
        Cache::put('assist-jrn-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return [
            'summary' => $describe() . " Reply with confirmation to proceed (token {$token}).",
            'confirm_token' => $token,
            // The cached copy is the authoritative resubmit; the response's
            // replay block may carry a masked variant for sensitive fields.
            'replay' => ($displayArgs ?? $replayArgs) + ['confirm_token' => $token],
        ];
    }

    /** Opening-balance preview — shows every posting line incl. the equity offset. */
    private function accOpeningPreview($user, array $pack): array
    {
        [$params, $rows] = $pack;
        $previewLines = [];
        $debits = 0.0;
        $credits = 0.0;
        foreach ($rows as $r) {
            $acc = $r['_account'];
            if ($acc->isDebitNormal()) {
                $previewLines[] = ['account' => "{$acc->account_number} {$acc->name}", 'debit' => $r['amount'], 'credit' => 0.0];
                $debits += $r['amount'];
            } else {
                $previewLines[] = ['account' => "{$acc->account_number} {$acc->name}", 'debit' => 0.0, 'credit' => $r['amount']];
                $credits += $r['amount'];
            }
        }
        $diff = $debits - $credits;
        if (abs($diff) > 0.0001) {
            $previewLines[] = ['account' => 'Opening Balance Equity (offset)',
                'debit' => $diff < 0 ? abs($diff) : 0.0, 'credit' => $diff > 0 ? $diff : 0.0];
        }

        $target = md5(json_encode($params));
        $token = self::issueConfirmToken('post_opening_balances', $target, $user);
        Cache::put('assist-jrn-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => 'post_opening_balances',
            'confirm_token' => $token,
            'arguments' => $params + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        $existingCount = Journal::query()->where('source_type', 'opening_balances')->where('status', 'posted')->count();
        $conflictIds = \Illuminate\Support\Facades\DB::table('acc_journal_lines as l')
            ->join('acc_journals as j', 'l.journal_id', '=', 'j.id')
            ->where('j.company_id', (int) session('current_company_id'))
            ->where('j.source_type', 'opening_balances')
            ->where('j.status', 'posted')
            ->whereIn('l.account_id', collect($rows)->pluck('account_id'))
            ->distinct()
            ->pluck('l.account_id');
        $conflicts = collect($rows)->whereIn('account_id', $conflictIds->all())
            ->map(fn ($r) => "{$r['_account']->account_number} {$r['_account']->name}")->implode(', ');
        $replace = $conflicts !== ''
            ? " Opening balance already posted for {$conflicts} — this submission will be REJECTED; remove them (adjust a posted balance with create_journal)."
            : ($existingCount ? " Adds a new opening journal alongside {$existingCount} existing one(s) — nothing is replaced." : ' This is the first opening-balances journal.');

        return [
            'summary' => 'About to post opening balances on ' . $params['entry_date'] . ': '
                . count($rows) . ' account(s), debits ' . number_format($debits, 2)
                . ' vs credits ' . number_format($credits, 2)
                . (abs($diff) > 0.0001 ? ' — the ' . number_format(abs($diff), 2) . ' difference posts to Opening Balance Equity' : ' — already even')
                . '.' . $replace . " Reply with confirmation to proceed (token {$token}).",
            'table' => self::tbl([
                $this->col('account', 'Account'), $this->col('debit', 'Debit', 'currency'),
                $this->col('credit', 'Credit', 'currency'),
            ], $previewLines),
            'confirm_token' => $token,
            'replay' => $params + ['confirm_token' => $token],
        ];
    }

    /** Read-only dry-run of the sufficiency guard for a friendlier preview note. */
    private function accSufficiencyNote(array $lines): string
    {
        try {
            app(LedgerService::class)->assertSufficientBalances($lines, (int) session('current_company_id'));
            return '';
        } catch (\Throwable $e) {
            return ' WARNING: ' . $e->getMessage();
        }
    }

    /** Pending-write checker wired into AssistantService's replay chain. */
    public static function pendingJournalConfirmation($user): ?array
    {
        $pending = Cache::get('assist-jrn-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id
            || (int) $token['company_id'] !== (int) session('current_company_id')
            || $token['tool'] !== $pending['tool']) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }
}
