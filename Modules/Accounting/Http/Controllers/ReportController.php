<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\AccountSubType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Support\TableParams;

class ReportController extends Controller
{
    use ExportsTable;
    /**
     * Per-account debit/credit totals for posted journals in a window.
     * Footer totals must be equal (Σ debits = Σ credits).
     */
    public function trialBalance(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $rows = $this->accountTotals($request);

        $accounts = $rows->map(fn ($r) => [
            'account_id' => $r->id,
            'account_number' => $r->account_number,
            'name' => $r->name,
            'account_type' => $r->account_type,
            'total_debit' => (float) $r->total_debit,
            'total_credit' => (float) $r->total_credit,
            'net' => (float) $r->total_debit - (float) $r->total_credit,
        ]);

        return response()->json([
            'data' => $accounts,
            'totals' => [
                'debit' => $accounts->sum('total_debit'),
                'credit' => $accounts->sum('total_credit'),
            ],
        ]);
    }

    /**
     * Income − Expenses grouped by account over a period.
     */
    public function profitLoss(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $rows = $this->accountTotals($request)->whereIn('account_type', ['income', 'expense']);

        $income = $rows->where('account_type', 'income')->map(fn ($r) => [
            'account_id' => $r->id,
            'account_number' => $r->account_number,
            'name' => $r->name,
            'amount' => (float) $r->total_credit - (float) $r->total_debit,
        ])->values();

        $expenses = $rows->where('account_type', 'expense')->map(fn ($r) => [
            'account_id' => $r->id,
            'account_number' => $r->account_number,
            'name' => $r->name,
            'amount' => (float) $r->total_debit - (float) $r->total_credit,
        ])->values();

        return response()->json([
            'income' => $income,
            'expenses' => $expenses,
            'total_income' => $income->sum('amount'),
            'total_expenses' => $expenses->sum('amount'),
            'net_profit' => $income->sum('amount') - $expenses->sum('amount'),
        ]);
    }

    /**
     * Cumulative balances at a point in time. Equity includes a computed
     * "Current Earnings" line (income − expenses to date) so the equation
     * Assets = Liabilities + Equity holds without a formal close process.
     */
    public function balanceSheet(Request $request): JsonResponse
    {
        $request->validate([
            'as_of' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $asOf = $request->input('as_of') ?: now()->toDateString();
        $rows = $this->accountTotals($request, null, $asOf);

        $section = function (string $type, bool $creditNormal) use ($rows) {
            return $rows->where('account_type', $type)->map(fn ($r) => [
                'account_id' => $r->id,
                'account_number' => $r->account_number,
                'name' => $r->name,
                'amount' => $creditNormal
                    ? (float) $r->total_credit - (float) $r->total_debit
                    : (float) $r->total_debit - (float) $r->total_credit,
            ])->values();
        };

        $assets = $section('asset', false);
        $liabilities = $section('liability', true);
        $equity = $section('equity', true);

        $incomeTotal = $rows->where('account_type', 'income')->sum(fn ($r) => $r->total_credit - $r->total_debit);
        $expenseTotal = $rows->where('account_type', 'expense')->sum(fn ($r) => $r->total_debit - $r->total_credit);
        $currentEarnings = (float) ($incomeTotal - $expenseTotal);

        if (abs($currentEarnings) > 0.0001) {
            $equity->push([
                'account_id' => null,
                'account_number' => '—',
                'name' => 'Current Period Earnings',
                'amount' => $currentEarnings,
            ]);
        }

        return response()->json([
            'as_of' => $asOf,
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'total_assets' => $assets->sum('amount'),
            'total_liabilities' => $liabilities->sum('amount'),
            'total_equity' => $equity->sum('amount'),
        ]);
    }

    /**
     * Ledger of posted lines in date order with a running balance.
     * Either a single account (account_id) or a whole sub-type
     * (account_type + account_sub_type) — all accounts sharing a type have
     * the same normal side, so the combined running balance is consistent.
     */
    public function ledger(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $request->validate([
            'account_id' => ['nullable', 'integer', 'min:1'],
            'account_sub_type' => ['nullable', 'string', 'max:100'],
            'account_type' => ['required_with:account_sub_type', Rule::in(['asset', 'liability', 'equity', 'income', 'expense'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $perPage = TableParams::perPage($request, 25);
        $page = max((int) $request->get('page', 1), 1);

        // Validate the branch filter even when no account is picked yet —
        // a foreign ?branch_id= must 403 rather than silently return an
        // empty page.
        $branchIds = $this->reportBranchIds($request);

        // Server-driven table mounts before an account is picked — return an
        // empty page instead of a validation error.
        if (! $request->filled('account_id') && ! $request->filled('account_sub_type')) {
            return response()->json([
                'data' => [],
                'account' => null,
                'opening_balance' => 0,
                'closing_balance' => 0,
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => $perPage,
                'total' => 0,
            ]);
        }

        $companyId = (int) session('current_company_id');
        $from = $request->input('from');
        $to = $request->input('to');

        if ($request->filled('account_sub_type')) {
            $accountType = $request->input('account_type');
            $subTypeCode = $request->input('account_sub_type');
            $accountIds = Account::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('account_type', $accountType)
                ->where('account_sub_type', $subTypeCode)
                ->pluck('id');
            $label = AccountSubType::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('account_type', $accountType)
                ->where('code', $subTypeCode)
                ->value('name') ?? str_replace('_', ' ', $subTypeCode);
            $account = [
                'id' => null,
                'account_number' => '—',
                'name' => "{$label} (sub-type)",
                'account_type' => $accountType,
            ];
            $debitNormal = in_array($accountType, ['asset', 'expense'], true);
        } else {
            $accountModel = Account::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->findOrFail($request->account_id);
            $accountIds = collect([$accountModel->id]);
            $account = $accountModel->only(['id', 'account_number', 'name', 'account_type']);
            $debitNormal = $accountModel->isDebitNormal();
        }

        // Opening balance = everything posted before the window (no `from`
        // means an unbounded window, so nothing precedes it).
        $opening = $from ? DB::table('acc_journal_lines as l')
            ->join('acc_journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.company_id', $companyId)
            ->whereIn('j.status', ['posted', 'voided'])
            ->whereIn('l.account_id', $accountIds)
            ->where('j.entry_date', '<', $from)
            ->when($branchIds !== null, fn ($q) => $q->whereIn('j.branch_id', $branchIds))
            ->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) as net')
            ->value('net') : 0;

        // Closing balance = opening + net movement across the whole window,
        // independent of pagination or search.
        $windowNet = DB::table('acc_journal_lines as l')
            ->join('acc_journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.company_id', $companyId)
            ->whereIn('j.status', ['posted', 'voided'])
            ->whereIn('l.account_id', $accountIds)
            ->when($from, fn ($q) => $q->where('j.entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('j.entry_date', '<=', $to))
            ->when($branchIds !== null, fn ($q) => $q->whereIn('j.branch_id', $branchIds))
            ->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) as net')
            ->value('net');

        // Each row carries its own cumulative net via a window function, so
        // the running balance stays correct on any page or filtered subset.
        $inner = DB::table('acc_journal_lines as l')
            ->join('acc_journals as j', 'j.id', '=', 'l.journal_id')
            ->join('acc_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.company_id', $companyId)
            ->whereIn('j.status', ['posted', 'voided'])
            ->whereIn('l.account_id', $accountIds)
            ->when($from, fn ($q) => $q->where('j.entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('j.entry_date', '<=', $to))
            ->when($branchIds !== null, fn ($q) => $q->whereIn('j.branch_id', $branchIds))
            ->select([
                'l.id', 'j.id as jid', 'j.journal_no', 'j.entry_date',
                'j.reference_number', 'j.memo as journal_memo', 'j.source_type',
                'l.debit', 'l.credit', 'l.memo',
                'a.account_number', 'a.name as account_name',
            ])
            ->selectRaw('SUM(l.debit - l.credit) OVER (ORDER BY j.entry_date, j.id, l.id) as cumulative');

        $entries = DB::query()->fromSub($inner, 't');

        if ($search = trim((string) $request->input('search', ''))) {
            $like = "%{$search}%";
            $entries->where(function ($q) use ($like) {
                $q->where('t.journal_no', 'like', $like)
                    ->orWhere('t.reference_number', 'like', $like)
                    ->orWhere('t.memo', 'like', $like)
                    ->orWhere('t.journal_memo', 'like', $like)
                    ->orWhere('t.source_type', 'like', $like)
                    ->orWhere('t.account_number', 'like', $like)
                    ->orWhere('t.account_name', 'like', $like);
            });
        }

        // A statement only reads correctly in chronological order.
        $entries->orderBy('t.entry_date')->orderBy('t.jid')->orderBy('t.id');

        $sign = $debitNormal ? 1 : -1;

        if ($resp = $this->maybeExport($request, (clone $entries)->cursor(), [
            ['key' => 'entry_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'journal_no', 'label' => __('Journal')],
            ['key' => 'source_type', 'label' => __('Source')],
            ['key' => 'reference_number', 'label' => __('Ref')],
            ['key' => 'account', 'label' => __('Account'), 'value' => fn ($r) => trim("{$r->account_number} {$r->account_name}")],
            ['key' => 'memo', 'label' => __('Memo'), 'value' => fn ($r) => $r->memo ?? $r->journal_memo],
            ['key' => 'debit', 'label' => __('Debit'), 'format' => 'money'],
            ['key' => 'credit', 'label' => __('Credit'), 'format' => 'money'],
            ['key' => 'balance', 'label' => __('Balance'), 'format' => 'money', 'value' => fn ($r) => $sign * ((float) $opening + (float) $r->cumulative)],
        ], 'general-ledger', 'General Ledger')) {
            return $resp;
        }

        $total = (clone $entries)->count();
        $offset = ($page - 1) * $perPage;
        $pageRows = (clone $entries)->offset($offset)->limit($perPage)->get();

        $data = $pageRows->map(fn ($l) => [
            'id' => $l->id,
            'entry_date' => $l->entry_date,
            'journal_no' => $l->journal_no,
            'reference_number' => $l->reference_number,
            'account' => trim("{$l->account_number} {$l->account_name}"),
            'memo' => $l->memo ?? $l->journal_memo,
            'source_type' => $l->source_type,
            'debit' => (float) $l->debit,
            'credit' => (float) $l->credit,
            'balance' => $sign * ((float) $opening + (float) $l->cumulative),
        ]);

        return response()->json([
            'data' => $data,
            'account' => $account,
            'opening_balance' => $sign * (float) $opening,
            'closing_balance' => $sign * ((float) $opening + (float) $windowNet),
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
        ]);
    }

    /**
     * Cash Flow — money in/out through flagged payment accounts over a
     * period. Driven by posted journal lines on is_payment_account accounts:
     * a debit is money in, a credit is money out. Per-account opening is the
     * net movement before the window (balances are journal-maintained).
     *
     * Params: from, to, branch_id, account_id.
     */
    public function cashFlow(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'account_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $companyId = (int) session('current_company_id');
        $branchIds = $this->reportBranchIds($request);
        $accessibleIds = \App\Support\BranchScope::accessibleIds();
        $from = $request->input('from');
        $to = $request->input('to');

        $accounts = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_payment_account', true)
            ->where('is_active', true)
            // The account list is a permission scope, not a filter: only
            // restricted users lose accounts (company-level/NULL accounts stay
            // company-only). An explicit ?branch_id= narrows the journal
            // lines below, never which accounts may appear.
            ->when($accessibleIds !== null, fn ($q) => $q->whereIn('branch_id', $accessibleIds))
            ->when($request->filled('account_id'), fn ($q) => $q->where('id', $request->integer('account_id')))
            ->orderBy('account_number')
            ->get();

        $perPage = TableParams::perPage($request, 25);
        $page = max((int) $request->get('page', 1), 1);

        if ($accounts->isEmpty()) {
            return response()->json([
                'from' => $from, 'to' => $to,
                'accounts' => [], 'categories' => [], 'data' => [],
                'totals' => ['opening' => 0, 'inflow' => 0, 'outflow' => 0, 'net' => 0, 'closing' => 0],
                'current_page' => 1, 'last_page' => 1, 'per_page' => $perPage, 'total' => 0,
            ]);
        }

        $accountById = $accounts->keyBy('id');
        $accountIds = $accounts->pluck('id');

        // Every posted line touching a payment account — needed from company
        // inception to compute openings, then sliced into the window.
        $lines = DB::table('acc_journal_lines as l')
            ->join('acc_journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.company_id', $companyId)
            ->whereIn('j.status', ['posted', 'voided'])
            ->whereIn('l.account_id', $accountIds)
            ->when($to, fn ($q) => $q->where('j.entry_date', '<=', $to))
            ->when($branchIds !== null, fn ($q) => $q->whereIn('j.branch_id', $branchIds))
            ->orderBy('j.entry_date')->orderBy('j.id')->orderBy('l.id')
            ->get([
                'l.id', 'l.account_id', 'l.debit', 'l.credit', 'l.memo',
                'j.journal_no', 'j.entry_date', 'j.reference_number', 'j.memo as journal_memo',
                'j.source_type', 'j.branch_id',
            ]);

        $categoryLabels = self::cashFlowCategories();

        $perAccount = [];
        foreach ($accounts as $a) {
            $perAccount[$a->id] = [
                'account_id' => $a->id,
                'account_number' => $a->account_number,
                'name' => $a->name,
                'opening' => 0.0, 'inflow' => 0.0, 'outflow' => 0.0, 'net' => 0.0, 'closing' => 0.0,
            ];
        }

        $categories = [];
        $rows = [];

        foreach ($lines as $l) {
            $account = $accountById->get($l->account_id);
            $debitNormal = $account?->isDebitNormal() ?? true;
            $moneyIn = $debitNormal ? (float) $l->debit : (float) $l->credit;
            $moneyOut = $debitNormal ? (float) $l->credit : (float) $l->debit;
            $net = $moneyIn - $moneyOut;

            $inWindow = (!$from || $l->entry_date >= $from) && (!$to || $l->entry_date <= $to);

            if (!$inWindow) {
                $perAccount[$l->account_id]['opening'] += $net;
                continue;
            }

            $perAccount[$l->account_id]['inflow'] += $moneyIn;
            $perAccount[$l->account_id]['outflow'] += $moneyOut;

            $key = $l->source_type ?: 'manual_journal';
            if (!isset($categories[$key])) {
                $categories[$key] = ['key' => $key, 'label' => $categoryLabels[$key] ?? ucwords(str_replace('_', ' ', $key)), 'inflow' => 0.0, 'outflow' => 0.0, 'net' => 0.0];
            }
            $categories[$key]['inflow'] += $moneyIn;
            $categories[$key]['outflow'] += $moneyOut;

            $rows[] = [
                'id' => $l->id,
                'entry_date' => $l->entry_date,
                'journal_no' => $l->journal_no,
                'category' => $categories[$key]['label'],
                'source_type' => $l->source_type,
                'reference_number' => $l->reference_number,
                'account' => "{$account->account_number} {$account->name}",
                'memo' => $l->memo ?? $l->journal_memo,
                'money_in' => $moneyIn,
                'money_out' => $moneyOut,
            ];
        }

        $accountRows = collect($perAccount)->map(function ($a) {
            $a['net'] = $a['inflow'] - $a['outflow'];
            $a['closing'] = $a['opening'] + $a['net'];

            return $a;
        })->values();

        $categoryRows = collect($categories)
            ->map(fn ($c) => $c + ['net' => $c['inflow'] - $c['outflow']])
            ->sortBy('label')
            ->values();

        // The transactions view is the high-volume payload — paginate it
        // server-side; accounts/categories/totals stay complete aggregates.
        $rows = collect($rows);

        if ($search = strtolower(trim((string) $request->input('search', '')))) {
            $rows = $rows->filter(fn ($r) => str_contains(strtolower(implode(' ', array_filter([
                $r['journal_no'] ?? '',
                $r['category'] ?? '',
                $r['source_type'] ?? '',
                $r['reference_number'] ?? '',
                $r['account'] ?? '',
                $r['memo'] ?? '',
            ]))), $search))->values();
        }

        $sortable = [
            'entry_date' => fn ($r) => (string) ($r['entry_date'] ?? ''),
            'journal_no' => fn ($r) => strtolower((string) ($r['journal_no'] ?? '')),
            'category' => fn ($r) => strtolower((string) ($r['category'] ?? '')),
            'reference_number' => fn ($r) => strtolower((string) ($r['reference_number'] ?? '')),
            'account' => fn ($r) => strtolower((string) ($r['account'] ?? '')),
            'memo' => fn ($r) => strtolower((string) ($r['memo'] ?? '')),
            'money_in' => fn ($r) => (float) ($r['money_in'] ?? 0),
            'money_out' => fn ($r) => (float) ($r['money_out'] ?? 0),
        ];
        if (isset($sortable[$request->input('sort')])) {
            $desc = strtolower((string) $request->input('dir')) === 'desc';
            $rows = $rows->sortBy($sortable[$request->input('sort')], SORT_REGULAR, $desc)->values();
        }

        if ($resp = $this->maybeExport($request, $rows->all(), [
            ['key' => 'entry_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'journal_no', 'label' => __('Journal')],
            ['key' => 'category', 'label' => __('Category')],
            ['key' => 'reference_number', 'label' => __('Ref')],
            ['key' => 'account', 'label' => __('Account')],
            ['key' => 'memo', 'label' => __('Memo')],
            ['key' => 'money_in', 'label' => __('Money In'), 'format' => 'money'],
            ['key' => 'money_out', 'label' => __('Money Out'), 'format' => 'money'],
        ], 'cash-flow', 'Cash Flow')) {
            return $resp;
        }

        $total = $rows->count();
        $offset = ($page - 1) * $perPage;

        return response()->json([
            'from' => $from,
            'to' => $to,
            'accounts' => $accountRows,
            'categories' => $categoryRows,
            'data' => $rows->slice($offset, $perPage)->values(),
            'totals' => [
                'opening' => round($accountRows->sum('opening'), 4),
                'inflow' => round($accountRows->sum('inflow'), 4),
                'outflow' => round($accountRows->sum('outflow'), 4),
                'net' => round($accountRows->sum('net'), 4),
                'closing' => round($accountRows->sum('closing'), 4),
            ],
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
        ]);
    }

    /** source_type → display label for the cash-flow category breakdown. */
    private static function cashFlowCategories(): array
    {
        return [
            'pos_sale' => __('POS Sales'),
            'pos_sale_payment' => __('Sale Payments'),
            'sales_return' => __('Sales Refunds'),
            'purchase_payment' => __('Supplier Payments'),
            'expense_payment' => __('Expense Payments'),
            'payslip_payment' => __('Payroll Payments'),
            'advance_salary' => __('Advance Salary'),
            'pos_register_movement' => __('Register Cash In/Out'),
            'pos_register_variance' => __('Register Short/Over'),
            'deposit' => __('Deposits'),
            'withdrawal' => __('Withdrawals'),
            'fund_transfer' => __('Fund Transfers'),
            'opening_balances' => __('Opening Balances'),
            'manual_journal' => __('Manual Journals'),
            'journal_reversal' => __('Reversals'),
        ];
    }

    /**
     * Resolve the permitted branch scope for raw DB::table report queries,
     * which bypass the BelongsToCompany global scope. An explicit
     * ?branch_id= is asserted against the user's access; otherwise
     * restricted users are narrowed to their accessible branches (every
     * journal is internally balanced, so a per-branch TB still ties out).
     * NULL = unrestricted (no filter needed); [] = no access (matches nothing).
     */
    private function reportBranchIds(Request $request): ?array
    {
        if ($request->filled('branch_id')) {
            \App\Support\BranchScope::assertCanAccess($request->integer('branch_id'));

            return [$request->integer('branch_id')];
        }

        return \App\Support\BranchScope::accessibleIds();
    }

    /**
     * Shared aggregate: live journal lines joined to accounts, grouped per
     * account. 'posted' AND 'voided' both count — a voided original is always
     * paired with a posted mirror reversal, so the pair nets to zero exactly
     * the way acc_accounts.current_balance is maintained. $from/$to override
     * the request window when given.
     */
    private function accountTotals(Request $request, ?string $from = null, ?string $to = null)
    {
        $from = $from ?? $request->input('from');
        $to = $to ?? $request->input('to');
        $companyId = (int) session('current_company_id');
        $branchIds = $this->reportBranchIds($request);

        return DB::table('acc_accounts as a')
            ->leftJoin('acc_journal_lines as l', 'l.account_id', '=', 'a.id')
            ->leftJoin('acc_journals as j', function ($join) use ($from, $to, $companyId, $branchIds) {
                $join->on('j.id', '=', 'l.journal_id')
                    ->whereIn('j.status', ['posted', 'voided'])
                    ->where('j.company_id', $companyId);
                if ($from) {
                    $join->where('j.entry_date', '>=', $from);
                }
                if ($to) {
                    $join->where('j.entry_date', '<=', $to);
                }
                if ($branchIds !== null) {
                    $join->whereIn('j.branch_id', $branchIds);
                }
            })
            ->where('a.company_id', $companyId)
            ->where('a.is_active', true)
            ->groupBy('a.id', 'a.account_number', 'a.name', 'a.account_type')
            ->select(
                'a.id', 'a.account_number', 'a.name', 'a.account_type',
                DB::raw('COALESCE(SUM(CASE WHEN j.id IS NOT NULL THEN l.debit ELSE 0 END), 0) as total_debit'),
                DB::raw('COALESCE(SUM(CASE WHEN j.id IS NOT NULL THEN l.credit ELSE 0 END), 0) as total_credit')
            )
            ->orderBy('a.account_number')
            ->get();
    }
}
