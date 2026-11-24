<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Modules\Accounting\Models\ReconStatement;

/**
 * Accounting → Statement Reconciliation — reads plus the low-risk work
 * (statement shell, line import, auto-match), replayed through the real
 * ReconciliationController so branch access, confirmed-statement locks,
 * duplicate detection and audit writes are the page's own.
 *
 * Deliberately left on the page (say so if asked): manual match/unmatch
 * of individual lines, write-off (creates a real draft journal), unbook,
 * line delete, the final confirm (irreversible) and statement delete.
 *
 * English contract: statement source (bank/mobile money/cash/other) and
 * line states read as words — "partially covered", "matched", "booked to
 * a journal" — never raw status codes; the account's bank details are
 * never surfaced.
 */
trait AccountingReconTools
{
    private const RECON_SOURCES = [
        'bank' => 'bank', 'bank statement' => 'bank',
        'mobile money' => 'mobile_money', 'mobile_money' => 'mobile_money', 'mm' => 'mobile_money',
        'cash' => 'cash',
        'other' => 'other',
    ];

    private const ACCOUNTING_RECON_TOOLS = [
        'list_reconciliations' => [
            'description' => 'Accounting → Reconciliation tab: the statement list — each bank/mobile-money/cash statement with its period, opening and closing balances, and how many lines are resolved. Filters: account (name or number), state (open | confirmed), search, sort, page. Requires journals.view.',
            'parameters' => [
                'account' => ['type' => 'string', 'description' => 'Payment account name or number'],
                'state' => ['type' => 'string', 'description' => 'open | confirmed'],
                'search' => ['type' => 'string', 'description' => 'Match by account name/number'],
                'sort' => ['type' => 'string', 'description' => 'period start | period end | opening | closing | state | created — default newest period end'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc'],
                'page' => ['type' => 'integer'],
            ],
            'permission' => 'journals.view', 'module' => 'Accounting', 'handler' => 't_recon_list',
        ],
        'get_reconciliation' => [
            'description' => 'Accounting → Reconciliation tab: the workbench for one statement — period, balances, every imported line with its state (open / partially covered / matched / booked to a journal), what each matched line ties to (journal numbers), the unresolved count, the expected closing figure and whether it ties. Identify by statement number (the # id), or "latest" for the newest. Requires journals.view.',
            'parameters' => [
                'statement' => ['type' => 'string', 'required' => true, 'description' => 'Statement number (e.g. "12"), or "latest"'],
            ],
            'permission' => 'journals.view', 'module' => 'Accounting', 'handler' => 't_recon_get',
        ],
        'create_reconciliation' => [
            'description' => 'Accounting → Reconciliation tab: create a statement to reconcile — the New Statement form. Required: account (a payment/money account, name or number), period start and end (Y-m-d), opening balance, source (bank | mobile money | cash | other). Optional: closing balance (can be declared later at confirm), location. The statement shell holds no lines — import them next. First call previews and issues a one-time confirm_token; wait for explicit user confirmation. Requires journals.create.',
            'parameters' => [
                'account' => ['type' => 'string', 'required' => true, 'description' => 'Payment/money account name or number'],
                'from' => ['type' => 'string', 'required' => true, 'description' => 'Period start, Y-m-d'],
                'to' => ['type' => 'string', 'required' => true, 'description' => 'Period end, Y-m-d'],
                'opening' => ['type' => 'number', 'required' => true, 'description' => 'Opening balance per the statement'],
                'closing' => ['type' => 'number', 'description' => 'Closing balance per the statement — optional now, required at confirm'],
                'source' => ['type' => 'string', 'required' => true, 'description' => 'bank | mobile money | cash | other'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code — company-level accounts only'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'journals.create', 'module' => 'Accounting', 'handler' => 't_recon_create',
        ],
        'import_reconciliation_lines' => [
            'description' => 'Accounting → Reconciliation tab: import statement lines onto an open statement — either structured rows (each: date, amount, optional description + reference) or pasted CSV text ("date,description,amount[,reference]" per line — bank exports usually paste straight in). Exact duplicates are skipped automatically; allow_duplicates forces them in. First call previews the row count against the statement and issues a one-time confirm_token; wait for explicit confirmation. Requires journals.create.',
            'parameters' => [
                'statement' => ['type' => 'string', 'required' => true, 'description' => 'Statement number, or "latest"'],
                'lines' => ['type' => 'array', 'description' => 'Each: date + amount + optional description/reference — e.g. [{"date":"2026-03-02","amount":-45.50,"description":"Bank fee"}]'],
                'csv' => ['type' => 'string', 'description' => 'Pasted CSV text — one "date,description,amount[,reference]" per line'],
                'allow_duplicates' => ['type' => 'boolean', 'description' => 'Force rows that look identical to an earlier import'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'journals.create', 'module' => 'Accounting', 'handler' => 't_recon_import',
        ],
        'auto_match_reconciliation' => [
            'description' => 'Accounting → Reconciliation tab: run auto-match on an open statement — every open line is matched to a single posted journal line with the same signed amount and a date within tolerance. Aggregate bank movements that need several journal lines stay open for manual matching on the page. First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires journals.create.',
            'parameters' => [
                'statement' => ['type' => 'string', 'required' => true, 'description' => 'Statement number, or "latest"'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'journals.create', 'module' => 'Accounting', 'handler' => 't_recon_auto_match',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_recon_list(array $a): array
    {
        $params = [];
        if (($ref = trim((string) ($a['account'] ?? ''))) !== '') {
            $acc = $this->accAccountResolve($ref);
            if (is_array($acc)) {
                return $acc;
            }
            $params['account_id'] = $acc->id;
        }
        if (($st = strtolower(trim((string) ($a['state'] ?? $a['status'] ?? '')))) !== '') {
            if (! in_array($st, ['open', 'confirmed'], true)) {
                return ['summary' => 'State is open or confirmed — which did you mean?'];
            }
            $params['status'] = $st;
        }
        if (trim((string) ($a['search'] ?? '')) !== '') {
            $params['search'] = trim((string) $a['search']);
        }
        if (($sort = $this->accSortMap((string) ($a['sort'] ?? ''), [
            'period start' => 'period_start', 'period end' => 'period_end',
            'opening' => 'opening_balance', 'closing' => 'closing_balance',
            'state' => 'status', 'status' => 'status', 'created' => 'created_at',
        ])) !== null) {
            $params['sort'] = $sort;
            $params['direction'] = strtolower((string) ($a['direction'] ?? '')) === 'asc' ? 'asc' : 'desc';
        }
        if (! empty($a['page'])) {
            $params['page'] = (int) $a['page'];
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\ReconciliationController::class)
            ->index(Request::create('/accounting/api/reconciliations', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($s) => [
            'statement' => '#' . $s['id'],
            'account' => isset($s['account']) ? "{$s['account']['account_number']} {$s['account']['name']}" : '—',
            'period' => substr((string) $s['period_start'], 0, 10) . ' → ' . substr((string) $s['period_end'], 0, 10),
            'source' => $this->accReconSourceLabel($s['source'] ?? ''),
            'opening' => (float) ($s['opening_balance'] ?? 0),
            'closing' => $s['closing_balance'] !== null ? (float) $s['closing_balance'] : '—',
            'lines resolved' => ($s['resolved_lines_count'] ?? 0) . ' of ' . ($s['lines_count'] ?? 0),
            'state' => $s['status'] === 'confirmed' ? 'confirmed' : 'open',
        ])->all();

        return [
            'summary' => count($rows)
                ? count($rows) . ' statement(s): ' . collect($rows)->map(fn ($r) => "{$r['statement']} {$r['account']} ({$r['period']}, {$r['state']})")->implode('; ') . '.'
                : 'No reconciliation statements yet — create_reconciliation starts one.',
            'table' => self::tbl([
                $this->col('statement', 'Statement'), $this->col('account', 'Account'),
                $this->col('period', 'Period'), $this->col('source', 'Source'),
                $this->col('opening', 'Opening', 'currency'), $this->col('closing', 'Closing', 'currency'),
                $this->col('lines resolved', 'Lines resolved'), $this->col('state', 'State'),
            ], $rows),
            'data' => $rows + ($page['next_page_url'] ? ['more' => true] : []),
        ];
    }

    private function t_recon_get(array $a): array
    {
        $stmt = $this->accReconResolve($a);
        if (is_array($stmt)) {
            return $stmt;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\ReconciliationController::class)
            ->show($stmt->fresh()));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $s = $d['statement'] ?? [];
        $sum = $d['summary'] ?? [];

        $lines = collect($s['lines'] ?? [])->map(function ($l) {
            $matched = collect($l['matches'] ?? [])->map(fn ($m) => $m['journal_line']['journal']['journal_no'] ?? null)->filter()->unique()->values();
            $booked = $l['booked_journal']['journal_no'] ?? null;
            return [
                'date' => substr((string) $l['line_date'], 0, 10),
                'description' => $l['description'] ?: '—',
                'reference' => $l['reference'] ?: '—',
                'amount' => (float) $l['amount'],
                'state' => $this->accReconLineLabel($l['status'] ?? ''),
                'tied to' => $booked ? "{$booked} (written off)" : ($matched->isNotEmpty() ? $matched->implode(', ') : '—'),
            ];
        })->all();

        $state = ($s['status'] ?? '') === 'confirmed' ? 'confirmed' : 'open';
        $summary = 'Statement #' . ($s['id'] ?? '?') . ' — '
            . (isset($s['account']) ? "{$s['account']['account_number']} {$s['account']['name']}" : 'account')
            . ', ' . substr((string) ($s['period_start'] ?? ''), 0, 10) . ' → ' . substr((string) ($s['period_end'] ?? ''), 0, 10)
            . ', ' . $this->accReconSourceLabel($s['source'] ?? '') . ' source, ' . $state . '. '
            . ($sum['lines'] ?? 0) . ' line(s): ' . ($sum['resolved'] ?? 0) . ' resolved'
            . ' (' . ($sum['matched'] ?? 0) . ' matched, ' . ($sum['booked'] ?? 0) . ' booked, '
            . ($sum['partial'] ?? 0) . ' partially covered, ' . ($sum['open'] ?? 0) . ' still open)'
            . '. Expected closing ' . number_format((float) ($sum['expected_closing'] ?? 0), 2)
            . (($sum['ties'] ?? false) ? ' — it ties to the declared closing.'
                : (isset($s['closing_balance']) && $s['closing_balance'] !== null
                    ? ' — does NOT tie to the declared ' . number_format((float) $s['closing_balance'], 2) . ' closing yet.'
                    : ' — no closing declared yet.'))
            . (($sum['unmatched_journal_lines'] ?? 0) > 0 ? ' ' . $sum['unmatched_journal_lines'] . ' journal line(s) on this account are still unmatched.' : '');

        return [
            'summary' => $summary,
            'table' => self::tbl([
                $this->col('date', 'Date'), $this->col('description', 'Description'),
                $this->col('reference', 'Reference'), $this->col('amount', 'Amount', 'currency'),
                $this->col('state', 'State'), $this->col('tied to', 'Tied to'),
            ], $lines),
            'data' => [
                'statement' => '#' . ($s['id'] ?? '?'),
                'account' => isset($s['account']) ? "{$s['account']['account_number']} {$s['account']['name']}" : '—',
                'period' => substr((string) ($s['period_start'] ?? ''), 0, 10) . ' → ' . substr((string) ($s['period_end'] ?? ''), 0, 10),
                'source' => $this->accReconSourceLabel($s['source'] ?? ''),
                'state' => $state,
                'opening' => (float) ($s['opening_balance'] ?? 0),
                'closing' => $s['closing_balance'] !== null ? (float) $s['closing_balance'] : null,
                'lines' => (int) ($sum['lines'] ?? 0),
                'resolved' => (int) ($sum['resolved'] ?? 0),
                'open' => (int) ($sum['open'] ?? 0),
                'partially covered' => (int) ($sum['partial'] ?? 0),
                'matched' => (int) ($sum['matched'] ?? 0),
                'booked' => (int) ($sum['booked'] ?? 0),
                'expected closing' => (float) ($sum['expected_closing'] ?? 0),
                'ties' => (bool) ($sum['ties'] ?? false),
                'unmatched journal lines' => (int) ($sum['unmatched_journal_lines'] ?? 0),
            ],
        ];
    }

    // =====================================================================
    // Writes — preview → one-time confirm_token → replay the controller
    // =====================================================================

    private function t_recon_create(array $a, $user): array
    {
        $accRef = trim((string) ($a['account'] ?? ''));
        if ($accRef === '') {
            return ['summary' => 'Which payment account does this statement belong to? Give me its name or number.'];
        }
        $acc = $this->accAccountResolve($accRef);
        if (is_array($acc)) {
            return $acc;
        }
        if (! $acc->is_payment_account) {
            return ['summary' => "{$acc->account_number} {$acc->name} is not a payment/money account — statements only exist for payment accounts. list_accounts with payment accounts on shows the choices."];
        }
        $from = trim((string) ($a['from'] ?? $a['period_start'] ?? ''));
        $to = trim((string) ($a['to'] ?? $a['period_end'] ?? ''));
        if ($from === '' || $to === '') {
            return ['summary' => 'Give me the statement period — from and to dates in Y-m-d.'];
        }
        if (! array_key_exists('opening', $a) || ! is_numeric($a['opening'])) {
            return ['summary' => 'What opening balance does the statement show?'];
        }
        $source = self::RECON_SOURCES[strtolower(trim((string) ($a['source'] ?? '')))] ?? null;
        if ($source === null) {
            return ['summary' => 'What is the source — bank, mobile money, cash or other?'];
        }

        $payload = [
            'account_id' => $acc->id,
            'period_start' => $from,
            'period_end' => $to,
            'opening_balance' => (float) $a['opening'],
            'source' => $source,
        ];
        if (isset($a['closing']) && is_numeric($a['closing'])) {
            $payload['closing_balance'] = (float) $a['closing'];
        }
        if (($locRef = trim((string) ($a['location'] ?? ''))) !== '') {
            $loc = $this->resolveTransferLocation($locRef);
            if (is_array($loc)) {
                return $loc;
            }
            $payload['branch_id'] = $loc; // 0 = company-level, passed through as null by the controller
        }

        $target = md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_reconciliation', $target, $user)) {
            return $this->accJournalPreview($user, 'create_reconciliation', $target, $a, function () use ($acc, $from, $to, $a, $source) {
                return 'About to open a ' . $this->accReconSourceLabel($source) . ' statement on '
                    . "{$acc->account_number} {$acc->name} for {$from} → {$to}, opening "
                    . number_format((float) $a['opening'], 2)
                    . (isset($a['closing']) && is_numeric($a['closing']) ? ', declared closing ' . number_format((float) $a['closing'], 2) : '')
                    . '. The shell holds no lines — import them next.';
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\ReconciliationController::class)
            ->store(Request::create('/accounting/api/reconciliations', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return ['summary' => 'Statement #' . ($d['id'] ?? '?') . ' opened on ' . "{$acc->account_number} {$acc->name} for {$from} → {$to}. Import its lines next — import_reconciliation_lines takes rows or pasted CSV."];
    }

    private function t_recon_import(array $a, $user): array
    {
        $stmt = $this->accReconResolve($a);
        if (is_array($stmt)) {
            return $stmt;
        }
        if ($stmt->status === 'confirmed') {
            return ['summary' => "Statement #{$stmt->id} is confirmed and locked — nothing more can be imported."];
        }
        $payload = [];
        $rowCount = 0;
        if (is_array($a['lines'] ?? null) && $a['lines'] !== []) {
            $rows = [];
            foreach (array_values($a['lines']) as $i => $r) {
                $rows[] = [
                    'line_date' => trim((string) ($r['date'] ?? $r['line_date'] ?? '')),
                    'description' => isset($r['description']) ? trim((string) $r['description']) : null,
                    'reference' => isset($r['reference']) ? trim((string) $r['reference']) : null,
                    'amount' => $r['amount'] ?? null,
                ];
            }
            $payload['lines'] = $rows;
            $rowCount += count($rows);
        }
        if (trim((string) ($a['csv'] ?? '')) !== '') {
            $payload['csv'] = trim((string) $a['csv']);
            $rowCount += count(array_filter(preg_split('/\r\n|\r|\n/', trim((string) $a['csv'])), fn ($l) => trim($l) !== ''));
        }
        if ($rowCount === 0) {
            return ['summary' => 'Give me the lines to import — either rows like [{"date":"2026-03-02","amount":-45.50,"description":"Bank fee"}] or pasted CSV text ("date,description,amount[,reference]" per line).'];
        }
        if (! empty($a['allow_duplicates'])) {
            $payload['allow_duplicates'] = true;
        }

        $target = $stmt->id . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'import_reconciliation_lines', $target, $user)) {
            return $this->accJournalPreview($user, 'import_reconciliation_lines', $target, $a + ['statement' => (string) $stmt->id], function () use ($stmt, $rowCount, $a) {
                return "About to import {$rowCount} line(s) onto statement #{$stmt->id} ({$stmt->account?->account_number} {$stmt->account?->name}, {$stmt->period_start->toDateString()} → {$stmt->period_end->toDateString()})."
                    . (empty($a['allow_duplicates']) ? ' Exact duplicates of earlier imports are skipped automatically.' : ' Duplicates are FORCED in.')
                    . ' Bad dates or zero amounts come back as row errors, not silent skips.';
            });
        }

        // The endpoint answers 422 when EVERY row fails — its per-row errors
        // are the useful part, so handle the response body on both paths.
        try {
            $res = app(\Modules\Accounting\Http\Controllers\ReconciliationController::class)
                ->importLines(Request::create("/accounting/api/reconciliations/{$stmt->id}/lines", 'POST', $payload), $stmt);
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $res = $e->getResponse();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return ['summary' => 'Not saved: ' . $e->getMessage()];
        }
        $d = $res->getData(true);
        $errors = $d['errors'] ?? [];
        $failed = $res->getStatusCode() >= 400;
        return [
            'summary' => ($failed ? 'Import refused — ' : '')
                . ($d['message'] ?? 'Import finished.')
                . ($errors ? ' ' . implode(' ', array_map('strval', array_slice($errors, 0, 5))) : ''),
            'data' => [
                'imported' => (int) ($d['imported'] ?? 0),
                'duplicates skipped' => count($d['duplicates'] ?? []),
                'row errors' => $errors,
            ],
        ];
    }

    private function t_recon_auto_match(array $a, $user): array
    {
        $stmt = $this->accReconResolve($a);
        if (is_array($stmt)) {
            return $stmt;
        }
        if ($stmt->status === 'confirmed') {
            return ['summary' => "Statement #{$stmt->id} is confirmed and locked — it is already fully resolved."];
        }
        $open = $stmt->lines()->where('status', 'open')->count();
        $target = (string) $stmt->id;
        if (! self::confirmTokenValid($a, 'auto_match_reconciliation', $target, $user)) {
            return $this->accJournalPreview($user, 'auto_match_reconciliation', $target, ['statement' => (string) $stmt->id], function () use ($stmt, $open) {
                return "About to auto-match statement #{$stmt->id}: {$open} open line(s) each pair to a single posted journal line with the same signed amount and a close date. Lines needing several journal lines stay open for manual matching on the page.";
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\ReconciliationController::class)
            ->autoMatch($stmt));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true);
        return ['summary' => ($d['message'] ?? 'Auto-match finished.') . ' Anything still open needs manual matching or a write-off on the Reconciliation page.'];
    }

    // =====================================================================
    // Resolution + labels
    // =====================================================================

    /** Statement by number, or "latest". */
    private function accReconResolve(array $a): ReconStatement|array
    {
        $ref = strtolower(trim((string) ($a['statement'] ?? $a['id'] ?? '')));
        if ($ref === '' || $ref === 'latest' || $ref === 'last' || $ref === 'newest') {
            $stmt = ReconStatement::query()->orderByDesc('id')->first();
            return $stmt ?: ['summary' => 'No reconciliation statements yet — create_reconciliation starts one.'];
        }
        $num = ctype_digit($ref) ? (int) $ref : (ctype_digit(ltrim($ref, '#')) ? (int) ltrim($ref, '#') : null);
        if ($num === null) {
            return ['summary' => "Which statement? Give me its number — list_reconciliations shows them (or say \"latest\")."];
        }
        $stmt = ReconStatement::query()->where('id', $num)->first();
        return $stmt ?: ['summary' => "No statement #{$num} — list_reconciliations shows what exists."];
    }

    private function accReconSourceLabel(string $source): string
    {
        return match (strtolower($source)) {
            'bank' => 'bank',
            'mobile_money' => 'mobile money',
            'cash' => 'cash',
            'other' => 'other',
            default => $this->posLabel($source),
        };
    }

    private function accReconLineLabel(string $status): string
    {
        return match (strtolower($status)) {
            'open' => 'open',
            'partial' => 'partially covered',
            'matched' => 'matched',
            'booked' => 'booked to a journal',
            default => $this->posLabel($status),
        };
    }
}
