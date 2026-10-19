<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Accounting\Models\JournalLine;
use Modules\Accounting\Models\ReconLine;
use Modules\Accounting\Models\ReconStatement;

/**
 * Bank / mobile-money statement reconciliation: import external statement
 * lines against a payment account, match them to posted journal lines on
 * that account, then confirm the statement once the balances tie.
 *
 * A journal line can be matched to at most one statement line ever — the
 * unique link is what turns "did the bank see this money" into a real
 * audit trail instead of a spreadsheet exercise.
 */
class ReconciliationController extends Controller
{
    /** Auto-match window: statement and journal dates may drift this far. */
    private const MATCH_TOLERANCE_DAYS = 3;

    /** Signed amounts must agree to within this to match. */
    private const AMOUNT_TOLERANCE = 0.005;

    public function index(): JsonResponse
    {
        $statements = ReconStatement::query()
            ->with('account:id,account_number,name')
            ->withCount(['lines', 'lines as matched_lines_count' => fn ($q) => $q->whereNotNull('matched_journal_line_id')])
            ->orderByDesc('period_end')
            ->paginate(25);

        return response()->json($statements);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => [
                'required',
                Rule::exists('acc_accounts', 'id')->where(fn ($q) =>
                    $q->where('company_id', (int) session('current_company_id'))
                      ->where('is_payment_account', true)
                      ->where('is_active', true)),
            ],
            'branch_id' => ['nullable', 'integer'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'opening_balance' => ['required', 'numeric'],
            'closing_balance' => ['nullable', 'numeric'],
            'source' => ['required', Rule::in(['bank', 'mobile_money', 'cash', 'other'])],
        ]);

        if (! empty($validated['branch_id'])) {
            BranchScope::assertCanAccess((int) $validated['branch_id']);
        }

        $statement = ReconStatement::create($validated + [
            'company_id' => (int) session('current_company_id'),
            'created_by' => Auth::id(),
        ]);

        $this->logAudit('statement_created', $statement, [
            'account_id' => $statement->account_id,
            'period' => $statement->period_start->toDateString() . ' — ' . $statement->period_end->toDateString(),
            'source' => $statement->source,
        ]);

        return response()->json(['data' => $statement->load('account:id,account_number,name')], 201);
    }

    public function show(ReconStatement $statement): JsonResponse
    {
        $statement->load(['account:id,account_number,name', 'lines.journalLine.journal:id,journal_no,entry_date']);

        $matchedIds = $this->matchedJournalLineIds();

        // Posted journal lines on this account in the statement window
        // (auto-match tolerance applied on both ends), still unmatched.
        $candidates = JournalLine::query()
            ->select(['acc_journal_lines.*', 'j.journal_no', 'j.entry_date', 'j.id as journal_id'])
            ->join('acc_journals as j', 'j.id', '=', 'acc_journal_lines.journal_id')
            ->where('j.status', 'posted')
            ->where('j.company_id', $statement->company_id)
            ->where('acc_journal_lines.account_id', $statement->account_id)
            ->whereBetween('j.entry_date', [
                $statement->period_start->copy()->subDays(self::MATCH_TOLERANCE_DAYS)->toDateString(),
                $statement->period_end->copy()->addDays(self::MATCH_TOLERANCE_DAYS)->toDateString(),
            ])
            ->when($matchedIds->isNotEmpty(), fn ($q) => $q->whereNotIn('acc_journal_lines.id', $matchedIds))
            ->orderBy('j.entry_date')
            ->limit(500)
            ->get();

        $lineSum = (float) $statement->lines->sum('amount');
        $expected = round((float) $statement->opening_balance + $lineSum, 4);

        return response()->json([
            'data' => [
                'statement' => $statement,
                'candidate_journal_lines' => $candidates,
                'summary' => [
                    'lines' => $statement->lines->count(),
                    'matched' => $statement->lines->whereNotNull('matched_journal_line_id')->count(),
                    'expected_closing' => $expected,
                    'ties' => $statement->closing_balance !== null
                        && abs($expected - (float) $statement->closing_balance) <= 0.01,
                    'unmatched_journal_lines' => $candidates->count(),
                ],
            ],
        ]);
    }

    /**
     * Import statement lines — either structured rows or pasted CSV text
     * ("date,description,amount[,reference]" per line).
     */
    public function importLines(Request $request, ReconStatement $statement): JsonResponse
    {
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement is locked.');

        $validated = $request->validate([
            'lines' => ['nullable', 'array', 'max:2000'],
            'lines.*.line_date' => ['required_with:lines', 'date'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
            'lines.*.reference' => ['nullable', 'string', 'max:100'],
            'lines.*.amount' => ['required_with:lines', 'numeric', 'not_in:0'],
            'csv' => ['nullable', 'string', 'max:100000'],
        ]);

        $rows = collect($validated['lines'] ?? []);

        if (! empty($validated['csv'])) {
            foreach (preg_split('/\r\n|\r|\n/', trim($validated['csv'])) as $i => $raw) {
                if (trim($raw) === '') {
                    continue;
                }
                $cells = str_getcsv($raw);
                $rows->push([
                    'line_date' => $cells[0] ?? null,
                    'description' => $cells[1] ?? null,
                    'amount' => is_numeric($cells[2] ?? null) ? (float) $cells[2] : null,
                    'reference' => $cells[3] ?? null,
                    '_csv_row' => $i + 1,
                ]);
            }
        }

        abort_if($rows->isEmpty(), 422, 'Nothing to import — provide lines or CSV text.');

        $errors = [];
        $insert = [];
        $companyId = (int) $statement->company_id;

        foreach ($rows as $i => $row) {
            $tag = isset($row['_csv_row']) ? "CSV row {$row['_csv_row']}" : 'Row ' . ($i + 1);
            $date = \DateTime::createFromFormat('Y-m-d', (string) ($row['line_date'] ?? ''))
                ?: \DateTime::createFromFormat('d/m/Y', (string) ($row['line_date'] ?? ''))
                ?: \DateTime::createFromFormat('m/d/Y', (string) ($row['line_date'] ?? ''));

            if (! $date) {
                $errors[] = "{$tag}: invalid date '" . ($row['line_date'] ?? '') . "'";
                continue;
            }
            if (! isset($row['amount']) || ! is_numeric($row['amount']) || (float) $row['amount'] == 0.0) {
                $errors[] = "{$tag}: amount must be a non-zero signed number";
                continue;
            }

            $insert[] = [
                'company_id' => $companyId,
                'statement_id' => $statement->id,
                'line_date' => $date->format('Y-m-d'),
                'description' => isset($row['description']) ? mb_substr((string) $row['description'], 0, 500) : null,
                'reference' => isset($row['reference']) ? mb_substr((string) $row['reference'], 0, 100) : null,
                'amount' => round((float) $row['amount'], 4),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if ($insert) {
            DB::table('acc_recon_lines')->insert($insert);
        }

        return response()->json([
            'message' => count($insert) . ' line(s) imported' . ($errors ? ', ' . count($errors) . ' skipped' : ''),
            'imported' => count($insert),
            'errors' => $errors,
        ], $errors && ! $insert ? 422 : 201);
    }

    /**
     * Auto-match every unmatched statement line to a posted journal line
     * on the same account: same signed amount, date within tolerance.
     * One journal line serves exactly one statement line.
     */
    public function autoMatch(ReconStatement $statement): JsonResponse
    {
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement is locked.');

        $used = $this->matchedJournalLineIds();
        $matched = 0;

        $statement->lines()
            ->whereNull('matched_journal_line_id')
            ->orderBy('line_date')
            ->get()
            ->each(function (ReconLine $line) use ($statement, &$used, &$matched) {
                $journalLine = $this->findCandidate($statement, $line, $used);

                if (! $journalLine) {
                    return;
                }

                $used->push($journalLine->id);
                $line->update([
                    'matched_journal_line_id' => $journalLine->id,
                    'match_type' => 'auto',
                    'matched_at' => now(),
                ]);
                $matched++;
            });

        return response()->json([
            'message' => "{$matched} line(s) auto-matched",
            'matched' => $matched,
        ]);
    }

    /** Manual match — the bookkeeper's judgment beats the heuristic. */
    public function match(Request $request, ReconStatement $statement): JsonResponse
    {
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement is locked.');

        $validated = $request->validate([
            'recon_line_id' => [
                'required',
                Rule::exists('acc_recon_lines', 'id')->where(fn ($q) =>
                    $q->where('statement_id', $statement->id)->whereNull('matched_journal_line_id')),
            ],
            'journal_line_id' => [
                'required',
                Rule::exists('acc_journal_lines', 'id')->where(fn ($q) =>
                    $q->where('account_id', $statement->account_id)
                      ->whereIn('journal_id', \Modules\Accounting\Models\Journal::withoutGlobalScopes()
                          ->where('company_id', $statement->company_id)
                          ->where('status', 'posted')
                          ->select('id'))),
            ],
        ]);

        // One-to-one globally — a journal line matched twice is a reconciliation bug.
        $alreadyMatched = ReconLine::withoutGlobalScopes()
            ->where('matched_journal_line_id', $validated['journal_line_id'])
            ->exists();
        abort_if($alreadyMatched, 422, 'That journal line is already matched to a statement line.');

        $line = $statement->lines()->findOrFail($validated['recon_line_id']);
        $line->update([
            'matched_journal_line_id' => $validated['journal_line_id'],
            'match_type' => 'manual',
            'matched_at' => now(),
        ]);

        return response()->json(['message' => 'Line matched.']);
    }

    public function unmatch(Request $request, ReconStatement $statement): JsonResponse
    {
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement is locked.');

        $validated = $request->validate([
            'recon_line_id' => [
                'required',
                Rule::exists('acc_recon_lines', 'id')->where(fn ($q) => $q->where('statement_id', $statement->id)),
            ],
        ]);

        $statement->lines()->whereKey($validated['recon_line_id'])->update([
            'matched_journal_line_id' => null,
            'match_type' => null,
            'matched_at' => null,
        ]);

        return response()->json(['message' => 'Match removed.']);
    }

    /**
     * Confirm = the bookkeeper closes the statement: opening + Σ lines
     * must tie to the declared closing balance. Confirmed statements are
     * immutable — the match trail stays for audit.
     */
    public function confirm(Request $request, ReconStatement $statement): JsonResponse
    {
        abort_if($statement->status === 'confirmed', 422, 'Statement is already confirmed.');

        $validated = $request->validate([
            'closing_balance' => ['required', 'numeric'],
        ]);

        $expected = round((float) $statement->opening_balance + (float) $statement->lines()->sum('amount'), 4);
        $closing = round((float) $validated['closing_balance'], 4);

        if (abs($expected - $closing) > 0.01) {
            return response()->json([
                'message' => "Statement doesn't tie: opening + lines = {$expected}, closing = {$closing}. "
                    . 'Import missing lines or fix wrong amounts first.',
            ], 422);
        }

        $statement->update([
            'closing_balance' => $closing,
            'status' => 'confirmed',
            'confirmed_by' => Auth::id(),
            'confirmed_at' => now(),
        ]);

        $unmatched = $statement->lines()->whereNull('matched_journal_line_id')->count();
        $this->logAudit('statement_confirmed', $statement, [
            'expected_closing' => $expected,
            'closing_balance' => $closing,
            'unmatched_lines' => $unmatched,
        ]);

        return response()->json([
            'message' => 'Statement confirmed' . ($unmatched ? " — {$unmatched} line(s) left unmatched" : ''),
            'data' => $statement->fresh(),
        ]);
    }

    public function destroy(ReconStatement $statement): JsonResponse
    {
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement cannot be deleted.');

        $this->logAudit('statement_deleted', $statement, [
            'account_id' => $statement->account_id,
            'period' => $statement->period_start->toDateString() . ' — ' . $statement->period_end->toDateString(),
            'lines' => $statement->lines()->count(),
            'matched' => $statement->lines()->whereNotNull('matched_journal_line_id')->count(),
        ]);
        $statement->delete(); // lines cascade

        return response()->json(['message' => 'Statement deleted.']);
    }

    /** Every journal line already claimed by any statement line. */
    private function matchedJournalLineIds()
    {
        return ReconLine::withoutGlobalScopes()->whereNotNull('matched_journal_line_id')->pluck('matched_journal_line_id');
    }

    private function findCandidate(ReconStatement $statement, ReconLine $line, $usedIds): ?JournalLine
    {
        $amount = (float) $line->amount;
        $isInflow = $amount > 0;
        $target = $line->line_date->getTimestamp();

        return JournalLine::query()
            ->select(['acc_journal_lines.*', 'j.entry_date'])
            ->join('acc_journals as j', 'j.id', '=', 'acc_journal_lines.journal_id')
            ->where('j.status', 'posted')
            ->where('j.company_id', $statement->company_id)
            ->where('acc_journal_lines.account_id', $statement->account_id)
            ->whereBetween('j.entry_date', [
                $line->line_date->copy()->subDays(self::MATCH_TOLERANCE_DAYS)->toDateString(),
                $line->line_date->copy()->addDays(self::MATCH_TOLERANCE_DAYS)->toDateString(),
            ])
            ->when($isInflow, fn ($q) => $q->whereRaw('ABS(acc_journal_lines.debit - ?) <= ?', [abs($amount), self::AMOUNT_TOLERANCE]))
            ->when(! $isInflow, fn ($q) => $q->whereRaw('ABS(acc_journal_lines.credit - ?) <= ?', [abs($amount), self::AMOUNT_TOLERANCE]))
            ->whereNotIn('acc_journal_lines.id', $usedIds->isEmpty() ? [0] : $usedIds)
            ->get()
            // Closest journal date wins — sorted in PHP so the same code
            // works on MySQL and the SQLite test database.
            ->sortBy(fn ($l) => abs(strtotime($l->entry_date) - $target))
            ->first();
    }

    private function logAudit(string $action, ReconStatement $statement, array $extra): void
    {
        try {
            AuditLog::withoutGlobalScopes()->create([
                'company_id' => $statement->company_id,
                'branch_id' => $statement->branch_id,
                'user_id' => Auth::id(),
                'module' => 'bank_reconciliation',
                'action' => $action,
                'subject_type' => 'ReconStatement',
                'subject_id' => $statement->id,
                'subject_name' => "Statement #{$statement->id}",
                'description' => "Reconciliation {$action} on statement #{$statement->id}",
                'new_values' => $extra,
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        } catch (\Throwable $ignored) {
        }
    }
}
