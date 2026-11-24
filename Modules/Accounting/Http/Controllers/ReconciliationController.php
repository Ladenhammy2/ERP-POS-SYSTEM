<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\SortsTable;
use App\Models\HRMbot\AuditLog;
use App\Support\BranchScope;
use App\Support\TableParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Accounting\Exceptions\ClosedAccountingPeriodException;
use Modules\Accounting\Models\ReconLine;
use Modules\Accounting\Models\ReconStatement;
use Modules\Accounting\Services\ReconciliationService;

/**
 * Bank / mobile-money statement reconciliation: import external statement
 * lines against a payment account, resolve each one — matched to a set of
 * posted journal lines on that account, or booked through a write-off
 * draft journal — then confirm once opening + Σ lines ties to the
 * declared closing AND every line is resolved.
 *
 * One bank movement can aggregate many ledger payments (daily cash / MM
 * settlements), so matching is one-statement-line ↔ many-journal-lines.
 * A journal line is claimed at most once globally — acc_recon_matches.
 * journal_line_id is UNIQUE, the DB itself refuses double claims.
 */
class ReconciliationController extends Controller
{
    use SortsTable;

    public function __construct(private ReconciliationService $recon) {}

    public function index(Request $request): JsonResponse
    {
        $query = ReconStatement::query()
            ->with('account:id,account_number,name')
            ->withCount([
                'lines',
                'lines as resolved_lines_count' => fn ($q) => $q->whereIn('status', [ReconLine::STATUS_MATCHED, ReconLine::STATUS_BOOKED]),
            ]);

        if ($request->filled('account_id')) {
            $query->where('account_id', $request->integer('account_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('account', fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('account_number', 'like', "%{$search}%"));
        }

        $this->applySort($query, $request, [
            'period_start' => 'acc_recon_statements.period_start',
            'period_end' => 'acc_recon_statements.period_end',
            'opening_balance' => 'acc_recon_statements.opening_balance',
            'closing_balance' => 'acc_recon_statements.closing_balance',
            'status' => 'acc_recon_statements.status',
            'created_at' => 'acc_recon_statements.created_at',
        ], 'acc_recon_statements.period_end', 'desc');

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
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
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'opening_balance' => ['required', 'numeric', 'max:999999999999'],
            'closing_balance' => ['nullable', 'numeric', 'max:999999999999'],
            'source' => ['required', Rule::in(['bank', 'mobile_money', 'cash', 'other'])],
        ]);

        // The statement's branch follows its account: a branch-tagged
        // payment account fixes the branch (and gates the writer); a
        // company-level account lets the submitted/session branch through.
        // Restricted users never mint NULL (company-level) statements.
        $account = \Modules\Accounting\Models\Account::withoutGlobalScopes()
            ->where('company_id', (int) session('current_company_id'))
            ->findOrFail($validated['account_id']);

        if ($account->branch_id !== null) {
            BranchScope::assertCanAccess((int) $account->branch_id);
            $branchId = (int) $account->branch_id;
        } else {
            $branchId = BranchScope::writableBranchId($request, session('current_branch_id'));
        }
        if (BranchScope::accessibleIds() !== null && $branchId === null) {
            return response()->json(['message' => __('Select a branch before creating a statement.')], 422);
        }

        $validated['branch_id'] = $branchId;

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
        $statement->load('account:id,account_number,name');

        $lines = $statement->lines()->with([
            'matches.journalLine.journal:id,journal_no,entry_date,status',
            'bookedJournal:id,journal_no,status',
        ])->get();

        // Computed per-line fields the workbench renders.
        $lines->each(function (ReconLine $l) {
            $l->covered_amount = $l->coveredAmount();
            $l->resolved = $l->isResolved();
        });
        $statement->setRelation('lines', $lines);
        $candidates = $this->recon->candidates($statement);

        return response()->json([
            'data' => [
                'statement' => $statement,
                'candidate_journal_lines' => $candidates,
                'summary' => $this->recon->summary($statement, $lines) + [
                    'unmatched_journal_lines' => $candidates->count(),
                ],
            ],
        ]);
    }

    /**
     * Import statement lines — structured rows or pasted CSV text
     * ("date,description,amount[,reference]" per line). Exact duplicate
     * rows (same date/amount/description/reference) are skipped, so
     * re-importing a file is safe; pass allow_duplicates to force.
     */
    public function importLines(Request $request, ReconStatement $statement): JsonResponse
    {
        $this->assertStatementAccess($statement);
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement is locked.');

        $validated = $request->validate([
            'lines' => ['nullable', 'array', 'max:2000'],
            'lines.*.line_date' => ['required_with:lines', 'date'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
            'lines.*.reference' => ['nullable', 'string', 'max:100'],
            'lines.*.amount' => ['required_with:lines', 'numeric', 'not_in:0'],
            'csv' => ['nullable', 'string', 'max:100000'],
            'allow_duplicates' => ['nullable', 'boolean'],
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

        // Date parsing order: ISO first (unambiguous), then the company's
        // configured format, then the two slash formats — one of them is
        // already covered by the company format in most installs.
        $companyFormat = \App\Models\Company::find((int) session('current_company_id'))?->date_format;
        $formats = array_values(array_unique(array_filter(['Y-m-d', $companyFormat, 'd/m/Y', 'm/d/Y'])));

        $allowDuplicates = (bool) ($validated['allow_duplicates'] ?? false);
        $existingHashes = $allowDuplicates
            ? collect()
            : $statement->lines()->whereNotNull('import_hash')->pluck('import_hash')->flip();

        $errors = [];
        $duplicates = [];
        $insert = [];
        $companyId = (int) $statement->company_id;
        $now = now();

        foreach ($rows as $i => $row) {
            $tag = isset($row['_csv_row']) ? "CSV row {$row['_csv_row']}" : 'Row ' . ($i + 1);

            $date = null;
            foreach ($formats as $fmt) {
                $parsed = \DateTime::createFromFormat('!' . $fmt, trim((string) ($row['line_date'] ?? '')));
                $parseErrors = \DateTime::getLastErrors();
                // PHP ≥8.2 returns false on a clean parse; older returns an
                // array with zeroed counts — accept either.
                if ($parsed && ($parseErrors === false || ($parseErrors['warning_count'] === 0 && $parseErrors['error_count'] === 0))) {
                    $date = $parsed;
                    break;
                }
            }
            if (! $date) {
                $errors[] = "{$tag}: invalid date '" . ($row['line_date'] ?? '') . "'";
                continue;
            }
            if (! isset($row['amount']) || ! is_numeric($row['amount']) || (float) $row['amount'] == 0.0) {
                $errors[] = "{$tag}: amount must be a non-zero signed number";
                continue;
            }

            $description = isset($row['description']) ? mb_substr((string) $row['description'], 0, 500) : null;
            $reference = isset($row['reference']) ? mb_substr((string) $row['reference'], 0, 100) : null;
            $amount = round((float) $row['amount'], 4);
            $hash = sha1($date->format('Y-m-d') . '|' . $amount . '|' . mb_strtolower((string) $description) . '|' . mb_strtolower((string) $reference));

            if ($existingHashes->has($hash)) {
                $duplicates[] = $tag;
                continue;
            }
            $existingHashes->put($hash, true);

            $insert[] = [
                'company_id' => $companyId,
                'statement_id' => $statement->id,
                'line_date' => $date->format('Y-m-d'),
                'description' => $description,
                'reference' => $reference,
                'amount' => $amount,
                'import_hash' => $hash,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($insert) {
            DB::table('acc_recon_lines')->insert($insert);
        }

        $skipped = count($errors) + count($duplicates);
        $message = __(':n line(s) imported', ['n' => count($insert)])
            . (count($duplicates) ? __(', :n skipped as duplicate', ['n' => count($duplicates)]) : '')
            . ($errors ? __(', :n failed', ['n' => count($errors)]) : '');

        return response()->json([
            'message' => $message,
            'imported' => count($insert),
            'duplicates' => $duplicates,
            'errors' => $errors,
        ], $skipped && ! $insert ? 422 : 201);
    }

    /** Delete one statement line (and its matches) on an open statement. */
    public function destroyLine(ReconStatement $statement, ReconLine $line): JsonResponse
    {
        $this->assertStatementAccess($statement);
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement is locked.');
        abort_if((int) $line->statement_id !== (int) $statement->id, 404);
        // A booked line owns a journal — deleting it would orphan that
        // journal (a draft could still post money with no recon trail).
        abort_if($line->status === ReconLine::STATUS_BOOKED, 422,
            'Line is booked to a journal — unbook it (or void the journal) before deleting.');

        $line->delete(); // matches cascade

        return response()->json(['message' => __('Line removed.')]);
    }

    /**
     * Auto-match every open statement line to a single posted journal
     * line: same signed amount, date within tolerance. Aggregate bank
     * lines that need several journal lines stay for manual matching.
     */
    public function autoMatch(ReconStatement $statement): JsonResponse
    {
        $this->assertStatementAccess($statement);
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement is locked.');

        $matched = $this->recon->autoMatch($statement);

        return response()->json([
            'message' => __(':n line(s) auto-matched', ['n' => $matched]),
            'matched' => $matched,
        ]);
    }

    /** Manual match — attach 1..N journal lines to one statement line. */
    public function match(Request $request, ReconStatement $statement): JsonResponse
    {
        $this->assertStatementAccess($statement);
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement is locked.');

        $validated = $request->validate([
            'recon_line_id' => [
                'required',
                Rule::exists('acc_recon_lines', 'id')->where(fn ($q) =>
                    $q->where('statement_id', $statement->id)->where('status', '!=', ReconLine::STATUS_BOOKED)),
            ],
            'journal_line_ids' => ['required', 'array', 'min:1', 'max:50'],
            'journal_line_ids.*' => ['integer', 'distinct'],
            'match_type' => ['nullable', Rule::in(['manual'])],
        ]);

        $line = $statement->lines()->findOrFail($validated['recon_line_id']);
        $count = $this->recon->attachMatches($statement, $line, $validated['journal_line_ids']);

        return response()->json(['message' => __(':n journal line(s) matched.', ['n' => $count])]);
    }

    /** Detach one match (match_id) or every match on the line. */
    public function unmatch(Request $request, ReconStatement $statement): JsonResponse
    {
        $this->assertStatementAccess($statement);
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement is locked.');

        $validated = $request->validate([
            'recon_line_id' => [
                'required',
                Rule::exists('acc_recon_lines', 'id')->where(fn ($q) => $q->where('statement_id', $statement->id)),
            ],
            'match_id' => ['nullable', 'integer'],
        ]);

        $line = $statement->lines()->findOrFail($validated['recon_line_id']);
        $this->recon->detach($line, $validated['match_id'] ?? null);

        return response()->json(['message' => __('Match removed.')]);
    }

    /**
     * Book an unexplained statement line as a draft journal — the Odoo
     * write-off path for bank fees, direct deposits and corrections the
     * ledger never saw. Maker-checker: it posts only after approval.
     */
    public function writeOff(Request $request, ReconStatement $statement, ReconLine $line): JsonResponse
    {
        $this->assertStatementAccess($statement);
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement is locked.');
        abort_if((int) $line->statement_id !== (int) $statement->id, 404);

        $validated = $request->validate([
            'account_id' => [
                'required',
                Rule::exists('acc_accounts', 'id')->where(fn ($q) =>
                    $q->where('company_id', (int) session('current_company_id'))
                      ->where('is_active', true)
                      ->where('account_sub_type', 'not like', '%_group')),
            ],
            'memo' => ['nullable', 'string', 'max:500'],
            'entry_date' => ['nullable', 'date'],
        ]);

        try {
            $journal = $this->recon->writeOff($statement, $line, (int) $validated['account_id'], $validated['memo'] ?? null, $validated['entry_date'] ?? null);
        } catch (ClosedAccountingPeriodException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->logAudit('line_written_off', $statement, [
            'recon_line_id' => $line->id,
            'journal_no' => $journal->journal_no,
            'amount' => (float) $line->amount,
        ]);

        return response()->json([
            'message' => __('Line booked as draft :no — it posts once approved in Journals.', ['no' => $journal->journal_no]),
            'data' => ['journal_id' => $journal->id, 'journal_no' => $journal->journal_no],
        ], 201);
    }

    /** Undo a write-off while its journal is still a draft. */
    public function unbook(ReconStatement $statement, ReconLine $line): JsonResponse
    {
        $this->assertStatementAccess($statement);
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement is locked.');
        abort_if((int) $line->statement_id !== (int) $statement->id, 404);

        $this->recon->unbook($line);

        return response()->json(['message' => __('Write-off discarded — line is open again.')]);
    }

    /**
     * Confirm = the bookkeeper closes the statement: opening + Σ lines
     * must tie to the declared closing AND every line must be resolved
     * (fully matched or booked). Confirmed statements are immutable —
     * the match trail stays for audit.
     */
    public function confirm(Request $request, ReconStatement $statement): JsonResponse
    {
        $this->assertStatementAccess($statement);
        abort_if($statement->status === 'confirmed', 422, 'Statement is already confirmed.');

        $validated = $request->validate([
            'closing_balance' => ['required', 'numeric', 'max:999999999999'],
        ]);

        $lines = $statement->lines()->with('matches.journalLine')->get();
        $unresolved = $lines->reject(fn (ReconLine $l) => $l->isResolved());
        if ($unresolved->isNotEmpty()) {
            return response()->json([
                'message' => __(':n statement line(s) still unresolved — match them to journal lines or write them off first.', ['n' => $unresolved->count()]),
                'unresolved_ids' => $unresolved->pluck('id'),
            ], 422);
        }

        $expected = round((float) $statement->opening_balance + (float) $lines->sum('amount'), 4);
        $closing = round((float) $validated['closing_balance'], 4);

        if (abs($expected - $closing) > ReconciliationService::TIE_TOLERANCE) {
            return response()->json([
                'message' => __("Statement doesn't tie: opening + lines = :expected, closing = :closing. Import missing lines or fix wrong amounts first.", ['expected' => $expected, 'closing' => $closing]),
            ], 422);
        }

        $statement->update([
            'closing_balance' => $closing,
            'status' => 'confirmed',
            'confirmed_by' => Auth::id(),
            'confirmed_at' => now(),
        ]);

        $this->logAudit('statement_confirmed', $statement, [
            'expected_closing' => $expected,
            'closing_balance' => $closing,
            'lines' => $lines->count(),
        ]);

        return response()->json([
            'message' => __('Statement confirmed — every line is resolved and the balance ties.'),
            'data' => $statement->fresh(),
        ]);
    }

    public function destroy(ReconStatement $statement): JsonResponse
    {
        $this->assertStatementAccess($statement);
        abort_if($statement->status === 'confirmed', 422, 'A confirmed statement cannot be deleted.');

        $booked = $statement->lines()->where('status', ReconLine::STATUS_BOOKED)->count();
        abort_if($booked > 0, 422,
            "{$booked} line(s) are booked to journals — unbook them (or void the journals) before deleting the statement.");

        $this->logAudit('statement_deleted', $statement, [
            'account_id' => $statement->account_id,
            'period' => $statement->period_start->toDateString() . ' — ' . $statement->period_end->toDateString(),
            'lines' => $statement->lines()->count(),
        ]);
        $statement->delete(); // lines + matches cascade

        return response()->json(['message' => __('Statement deleted.')]);
    }

    /**
     * Statement mutations gate on the statement's own branch — NULL is
     * company-level (unrestricted only), a positive id must be accessible.
     */
    private function assertStatementAccess(ReconStatement $statement): void
    {
        $statement->branch_id === null
            ? BranchScope::assertCanViewCompanyLevel()
            : BranchScope::assertCanAccess((int) $statement->branch_id);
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
