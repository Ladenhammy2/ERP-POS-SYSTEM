<?php

namespace Modules\Accounting\Http\Controllers;

use Modules\Accounting\Exceptions\ClosedAccountingPeriodException;
use Modules\Accounting\Exceptions\InsufficientBalanceException;
use Modules\Accounting\Exceptions\UnbalancedJournalException;
use Modules\Accounting\Exceptions\UnmappedAccountException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Models\HRMbot\AuditLog;
use App\Support\BranchScope;
use App\Support\Idempotent;
use Modules\Accounting\Models\AccPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\LedgerService;
use Modules\Accounting\Services\ReconciliationService;
use App\Support\TableParams;

class JournalController extends Controller
{
    use ExportsTable;
    use SortsTable;

    public function __construct(private LedgerService $ledger)
    {
    }

    protected function indexExportColumns(): array
    {
        return [
            ['key' => 'journal_no', 'label' => __('Journal #')],
            ['key' => 'entry_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'source_type', 'label' => __('Source')],
            ['key' => 'reference_number', 'label' => __('Reference')],
            ['key' => 'memo', 'label' => __('Memo')],
            ['key' => 'total_debit', 'label' => __('Debit'), 'format' => 'money'],
            ['key' => 'total_credit', 'label' => __('Credit'), 'format' => 'money'],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'creator.name', 'label' => __('Created By')],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = Journal::query()
            ->with(['creator:id,name', 'lines.account:id,account_number,name'])
            ->withSum('lines as total_debit', 'debit')
            ->withSum('lines as total_credit', 'credit')
            ->leftJoin('users as creators', 'acc_journals.created_by', '=', 'creators.id')
            ->select('acc_journals.*');

        if ($request->filled('from')) {
            $query->where('acc_journals.entry_date', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $query->where('acc_journals.entry_date', '<=', $request->to);
        }
        if ($request->filled('status')) {
            $query->where('acc_journals.status', $request->status);
        }
        if ($request->filled('source_type')) {
            $query->where('acc_journals.source_type', $request->source_type);
        }
        if ($request->filled('account_id')) {
            $query->whereHas('lines', fn ($q) => $q->where('account_id', $request->account_id));
        }
        if ($request->filled('branch_id')) {
            BranchScope::assertCanAccess((int) $request->branch_id);
            $query->where('acc_journals.branch_id', $request->integer('branch_id'));
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('journal_no', 'like', "%{$search}%")
                  ->orWhere('reference_number', 'like', "%{$search}%")
                  ->orWhere('memo', 'like', "%{$search}%")
                  ->orWhere('creators.name', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'journal_no' => 'acc_journals.journal_no',
            'entry_date' => 'acc_journals.entry_date',
            'source_type' => 'acc_journals.source_type',
            'reference_number' => 'acc_journals.reference_number',
            'memo' => 'acc_journals.memo',
            'amount' => 'total_debit',
            'total_debit' => 'total_debit',
            'total_credit' => 'total_credit',
            'status' => 'acc_journals.status',
            'creator' => 'creators.name',
        ], 'acc_journals.entry_date', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->indexExportColumns(), 'journals', 'Journal Entries')) {
            return $resp;
        }

        $journals = $query->paginate(TableParams::perPage($request, 25));

        return response()->json($journals);
    }

    public function show(Journal $journal): JsonResponse
    {
        return response()->json([
            'data' => $journal->load(['lines.account:id,account_number,name,account_type', 'creator:id,name', 'reversalJournal:id,journal_no']),
        ]);
    }

    /**
     * Manual journals land as DRAFTS — maker-checker: they only move money
     * once a second user approves them (POST journals/{id}/approve).
     * Lines are restricted to active leaf accounts.
     */
    public function store(Request $request): JsonResponse
    {
        // Normalize before validation — `exists:currencies` is exact-match.
        if ($request->filled('currency_code')) {
            $request->merge(['currency_code' => strtoupper(trim((string) $request->input('currency_code')))]);
        }

        $validated = $request->validate([
            'entry_date' => [
                'required', 'date', 'before_or_equal:today',
                'after_or_equal:' . AccPeriod::manualEntryFloor((int) session('current_company_id')),
            ],
            'client_request_id' => Idempotent::rule(),
            'reference_number' => ['nullable', 'string', 'max:100'],
            'memo' => ['nullable', 'string', 'max:1000', 'max:2000'],
            // FX capture — when the underlying document was in a foreign
            // currency, the journal records what it was and at what rate
            // it was converted (base = foreign × fx_rate).
            'currency_code' => ['nullable', 'string', 'size:3', 'exists:currencies,code'],
            'fx_rate' => ['required_with:currency_code', 'nullable', 'numeric', 'gt:0', 'max:999999999'],
            'foreign_amount' => ['required_with:currency_code', 'nullable', 'numeric', 'gt:0', 'max:999999999999'],
            // Optional explicit target branch — 0 = company-level. Shape
            // only here; existence/company/access all asserted inside
            // writableBranchId() (403 on foreign branches), matching POS.
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'lines' => ['required', 'array', 'min:2', 'max:200'],
            'lines.*.account_id' => [
                'required',
                Rule::exists('acc_accounts', 'id')->where(function ($q) {
                    $q->where('company_id', (int) session('current_company_id'))
                      ->where('is_active', true)
                      ->where('account_sub_type', 'not like', '%_group');
                }),
            ],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ]);

        // Branch-aware write: 0 = company-level (unrestricted only),
        // positive = assertCanAccess. A restricted user with no working
        // branch would mint a NULL draft they cannot see or approve.
        $branchId = BranchScope::writableBranchId($request, session('current_branch_id'));
        if (BranchScope::accessibleIds() !== null && $branchId === null) {
            return response()->json(['message' => __('Select a branch before creating a journal entry.')], 422);
        }

        // Idempotent replay — a retried submission returns its original
        // draft instead of booking a second one.
        if ($existing = Idempotent::existing(Journal::class, $request)) {
            return response()->json([
                'message' => __('Journal already saved as draft — it posts to the ledger once approved'),
                'data' => $existing->load('lines.account:id,account_number,name'),
                'deduplicated' => true,
            ], 200);
        }

        try {
            $journal = Idempotent::run($request, Journal::class, fn () =>
                DB::transaction(function () use ($validated, $branchId) {
                    $this->ledger->assertSufficientBalances($validated['lines'], (int) session('current_company_id'));

                    return $this->ledger->draft([
                        'entry_date' => $validated['entry_date'],
                        'branch_id' => $branchId,
                        'reference_number' => $validated['reference_number'] ?? null,
                        'memo' => $validated['memo'] ?? null,
                        'source_type' => 'manual_journal',
                        'client_request_id' => $validated['client_request_id'] ?? null,
                        'currency_code' => $validated['currency_code'] ?? null,
                        'fx_rate' => $validated['fx_rate'] ?? null,
                        'foreign_amount' => $validated['foreign_amount'] ?? null,
                        'lines' => $validated['lines'],
                    ]);
                })
            );
        } catch (InsufficientBalanceException|UnbalancedJournalException|ClosedAccountingPeriodException|UnmappedAccountException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->logAudit('created', $journal);

        return response()->json([
            'message' => __('Journal saved as draft — it posts to the ledger once approved'),
            'data' => $journal->load('lines.account:id,account_number,name'),
        ], 201);
    }

    /**
     * Approve a draft journal — this is the moment money actually moves.
     * Segregation of duties is enforced inside LedgerService::approve()
     * (creator ≠ approver for non-admins, branch access, open period).
     */
    public function approve(Journal $journal): JsonResponse
    {
        try {
            $journal = $this->ledger->approve($journal->loadMissing('lines'));
        } catch (InsufficientBalanceException|ClosedAccountingPeriodException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->logAudit('approved', $journal);

        return response()->json([
            'message' => __('Journal :no approved and posted', ['no' => $journal->journal_no]),
            'data' => $journal,
        ]);
    }

    /**
     * Discard a draft — only drafts can be deleted; posted journals are
     * immutable and must be voided via reversal instead.
     */
    public function destroy(Journal $journal): JsonResponse
    {
        $this->logAudit('draft_discarded', $journal);
        $this->ledger->discardDraft($journal);
        $this->releaseReconClaims($journal);

        return response()->json(['message' => __('Draft :no discarded', ['no' => $journal->journal_no])]);
    }

    /**
     * Post opening balances for go-live: each account's balance is posted on
     * its normal side, offset against Opening Balance Equity. Every call
     * posts a NEW journal — opening journals accumulate, so accounts can be
     * opened in batches. An account that already has a posted opening
     * balance is rejected (adjust it via a manual journal) — re-posting it
     * would silently double-count the balance.
     */
    public function openingBalances(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'entry_date' => ['required', 'date'],
            'client_request_id' => Idempotent::rule(),
            'memo' => ['nullable', 'string', 'max:2000'],
            'balances' => ['required', 'array', 'min:1'],
            'balances.*.account_id' => [
                'required',
                Rule::exists('acc_accounts', 'id')->where('company_id', (int) session('current_company_id')),
            ],
            'balances.*.amount' => ['required', 'numeric', 'min:0'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        // Same branch write contract as store() — the opening journal
        // lands where the actor is authorized to post.
        $branchId = BranchScope::writableBranchId($request, session('current_branch_id'));
        if (BranchScope::accessibleIds() !== null && $branchId === null) {
            return response()->json(['message' => __('Select a branch before posting opening balances.')], 422);
        }

        // Idempotent replay — a retried submission returns its original
        // journal instead of posting a second opening batch.
        if ($existing = Idempotent::existing(Journal::class, $request)) {
            return response()->json([
                'message' => __('Opening balances already posted as :no', ['no' => $existing->journal_no]),
                'data' => $existing->load('lines.account:id,account_number,name'),
                'deduplicated' => true,
            ], 200);
        }

        $companyId = (int) session('current_company_id');
        $accounts = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', collect($validated['balances'])->pluck('account_id'))
            ->get()
            ->keyBy('id');

        // An account's opening balance is set once — every submission adds
        // a new journal, so re-submitting an account would double-count it.
        $submittedIds = collect($validated['balances'])
            ->filter(fn ($row) => round((float) $row['amount'], 4) > 0)
            ->pluck('account_id')->unique()->all();
        $conflictIds = DB::table('acc_journal_lines as l')
            ->join('acc_journals as j', 'l.journal_id', '=', 'j.id')
            ->where('j.company_id', $companyId)
            ->where('j.source_type', 'opening_balances')
            ->where('j.status', 'posted')
            ->whereIn('l.account_id', $submittedIds)
            ->distinct()
            ->pluck('l.account_id');
        if ($conflictIds->isNotEmpty()) {
            $names = $accounts->only($conflictIds->all())
                ->map(fn ($a) => "{$a->account_number} {$a->name}")
                ->implode(', ');
            return response()->json([
                'message' => __('Opening balance already posted for :accounts — adjust them with a manual journal instead.', ['accounts' => $names]),
            ], 422);
        }

        $lines = [];
        $debits = 0.0;
        $credits = 0.0;

        foreach ($validated['balances'] as $row) {
            $amount = round((float) $row['amount'], 4);
            if ($amount <= 0) {
                continue;
            }

            $account = $accounts->get($row['account_id']);
            if (!$account || !$account->is_active || str_ends_with((string) $account->account_sub_type, '_group')) {
                return response()->json(['message' => __('Opening balances can only be posted to active non-group accounts.')], 422);
            }

            if ($account->isDebitNormal()) {
                $lines[] = ['account_id' => $account->id, 'debit' => $amount, 'memo' => 'Opening balance'];
                $debits += $amount;
            } else {
                $lines[] = ['account_id' => $account->id, 'credit' => $amount, 'memo' => 'Opening balance'];
                $credits += $amount;
            }
        }

        if (empty($lines)) {
            return response()->json(['message' => __('Provide at least one non-zero opening balance.')], 422);
        }

        // Offset the net opening position against Opening Balance Equity.
        $difference = round($debits - $credits, 4);
        if ($difference > 0) {
            $lines[] = ['account_key' => 'equity.opening_balance', 'credit' => $difference, 'memo' => 'Opening balance offset'];
        } elseif ($difference < 0) {
            $lines[] = ['account_key' => 'equity.opening_balance', 'debit' => abs($difference), 'memo' => 'Opening balance offset'];
        }

        try {
            $journal = Idempotent::run($request, Journal::class, fn () =>
                $this->ledger->post([
                    'entry_date' => $validated['entry_date'],
                    'reference_number' => 'OPENING-BALANCES',
                    'source_type' => 'opening_balances',
                    'branch_id' => $branchId,
                    'memo' => $validated['memo'] ?? 'Opening balances',
                    'client_request_id' => $validated['client_request_id'] ?? null,
                    'lines' => $lines,
                ])
            );
        } catch (UnbalancedJournalException|ClosedAccountingPeriodException|UnmappedAccountException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->logAudit('opening_balances_posted', $journal);

        return response()->json([
            'message' => __('Opening balances posted as :no', ['no' => $journal->journal_no]),
            'data' => $journal->load('lines.account:id,account_number,name'),
        ], 201);
    }

    /**
     * Void a posted journal via a reversal entry. Posted journals are
     * immutable — this is the only correction path.
     */
    public function void(Request $request, Journal $journal): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        try {
            $reversal = $this->ledger->reverse($journal->load('lines'), "Void: {$validated['reason']}");
        } catch (ClosedAccountingPeriodException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->releaseReconClaims($journal);
        $this->logAudit('voided', $journal, ['reason' => $validated['reason'], 'reversal' => $reversal->journal_no]);

        return response()->json([
            'message' => __('Journal voided via reversal :no', ['no' => $reversal->journal_no]),
            'data' => $journal->fresh()->load('reversalJournal:id,journal_no'),
        ]);
    }

    /**
     * Account picker for journal line forms.
     */
    public function accounts(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $payload = Cache::remember('lookup:journal-accounts:' . sha1(json_encode([
            'company_id' => (int) session('current_company_id'),
            'branch_id' => session('current_branch_id'),
            'user_id' => (int) Auth::id(),
            'access' => BranchScope::accessibleIds(),
            'search' => $search,
        ])), now()->addSeconds(60), function () use ($search) {
            $query = Account::query()->where('is_active', true);

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('account_number', 'like', "%{$search}%");
                });
            }

            return ['data' => $query->orderBy('account_number')->limit(50)->get(['id', 'account_number', 'name', 'account_type'])];
        });

        return response()->json($payload);
    }

    /**
     * A voided/discarded journal releases its reconciliation claims —
     * booked statement lines reopen and open-statement matches are freed.
     * Failure must not block the void itself, so it fails soft.
     */
    private function releaseReconClaims(Journal $journal): void
    {
        try {
            app(ReconciliationService::class)->releaseJournal($journal->id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('recon release failed after journal void/discard', [
                'journal_id' => $journal->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function logAudit(string $action, Journal $journal, array $extra = []): void
    {
        AuditLog::create([
            'company_id' => $journal->company_id ?? session('current_company_id'),
            'branch_id' => $journal->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'accounting_journal',
            'action' => $action,
            'subject_type' => 'Journal',
            'subject_id' => $journal->id,
            'subject_name' => $journal->journal_no,
            'description' => "Journal {$journal->journal_no} {$action}",
            'new_values' => array_merge($journal->fresh()->getAttributes(), $extra),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
