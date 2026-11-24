<?php

namespace Modules\Accounting\Http\Controllers;

use Modules\Accounting\Exceptions\ClosedAccountingPeriodException;
use Modules\Accounting\Exceptions\InsufficientBalanceException;
use Modules\Accounting\Exceptions\UnbalancedJournalException;
use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use App\Support\Idempotent;
use Modules\Accounting\Models\AccPeriod;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\LedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TransferController extends Controller
{
    public function __construct(private LedgerService $ledger)
    {
    }

    /**
     * Fund transfer between two accounts — a balanced two-line journal.
     * Saved as a DRAFT: money only moves once a second user approves the
     * journal, so a single person cannot move funds between tills/banks
     * unobserved.
     */
    public function store(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        $leafAccount = Rule::exists('acc_accounts', 'id')->where(function ($q) use ($companyId) {
            $q->where('company_id', $companyId)
              ->where('is_active', true)
              ->where('account_sub_type', 'not like', '%_group');
        });

        $validated = $request->validate([
            'from_account_id' => ['required', 'different:to_account_id', $leafAccount],
            'to_account_id' => ['required', $leafAccount],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'entry_date' => [
                'required', 'date', 'before_or_equal:today',
                'after_or_equal:' . AccPeriod::manualEntryFloor($companyId),
            ],
            'client_request_id' => Idempotent::rule(),
            'memo' => ['nullable', 'string', 'max:1000'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        // Branch-aware write: 0 = company-level (unrestricted only),
        // positive = assertCanAccess. A restricted user with no working
        // branch would mint a NULL draft they cannot see or approve.
        $branchId = \App\Support\BranchScope::writableBranchId($request, session('current_branch_id'));
        if (\App\Support\BranchScope::accessibleIds() !== null && $branchId === null) {
            return response()->json(['message' => __('Select a branch before creating a transfer.')], 422);
        }

        if ($existing = Idempotent::existing(Journal::class, $request)) {
            return response()->json([
                'message' => __('Transfer already saved as draft — it posts to the ledger once approved'),
                'data' => $existing->load('lines.account:id,account_number,name'),
                'deduplicated' => true,
            ], 200);
        }

        $lines = [
            ['account_id' => (int) $validated['to_account_id'], 'debit' => (float) $validated['amount']],
            ['account_id' => (int) $validated['from_account_id'], 'credit' => (float) $validated['amount']],
        ];

        try {
            // Single transaction: the sufficiency check locks the account
            // rows, so a concurrent transfer can't spend the same balance.
            $journal = Idempotent::run($request, Journal::class, fn () =>
                DB::transaction(function () use ($validated, $companyId, $lines, $branchId) {
                    $this->ledger->assertSufficientBalances($lines, $companyId);

                    return $this->ledger->draft([
                        'entry_date' => $validated['entry_date'],
                        'branch_id' => $branchId,
                        'memo' => $validated['memo'] ?? 'Fund transfer',
                        'source_type' => 'fund_transfer',
                        'client_request_id' => $validated['client_request_id'] ?? null,
                        'lines' => $lines,
                    ]);
                })
            );
        } catch (InsufficientBalanceException|UnbalancedJournalException|ClosedAccountingPeriodException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Money movement is audited at creation AND at approval (the journal
        // approval writes its own audit row via JournalController::approve).
        AuditLog::create([
            'company_id' => $companyId,
            'branch_id' => $journal->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'accounting_journal',
            'action' => 'fund_transfer_drafted',
            'subject_type' => 'Journal',
            'subject_id' => $journal->id,
            'subject_name' => $journal->journal_no,
            'description' => "Fund transfer draft {$journal->journal_no}: {$validated['amount']} "
                . "from account #{$validated['from_account_id']} to #{$validated['to_account_id']}",
            'new_values' => [
                'journal_id' => $journal->id,
                'from_account_id' => (int) $validated['from_account_id'],
                'to_account_id' => (int) $validated['to_account_id'],
                'amount' => (float) $validated['amount'],
                'entry_date' => $validated['entry_date'],
                'memo' => $validated['memo'] ?? null,
                'status' => 'draft',
            ],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return response()->json([
            'message' => __('Transfer saved as draft — it posts to the ledger once approved'),
            'data' => $journal->load('lines.account:id,account_number,name'),
        ], 201);
    }
}
