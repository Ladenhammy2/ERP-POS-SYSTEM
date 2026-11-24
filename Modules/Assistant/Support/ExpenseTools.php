<?php

namespace Modules\Assistant\Support;

use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpenseCategory;
use App\Models\POSbot\ExpensePayment;
use App\Models\POSbot\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Expense tools — the full Expenses + Expense Categories pages, replayed
 * through the real controllers so branch scoping, backdate policy,
 * duplicate-reference guards, approval segregation-of-duties, register
 * drawer rules for cash, idempotency, journal posting/voiding and audit
 * rows behave identically to the UI.
 *
 *   DRAFT ──submit──▶ SUBMITTED ──approve──▶ APPROVED ──payments──▶ PAID
 *      │                 │                       │
 *      └──edit (creator) └──reject (reason)      └──cancel (reason; voids journals)
 *
 * Expense analytics answer "how much was spent on X": list_expenses with
 * filters, expenses_summary for period totals, expense_breakdown for the
 * per-category spend split, list_expense_payments per expense.
 * Every write previews first with a one-time confirm_token.
 */
trait ExpenseTools
{
    private const EXPENSE_TOOLS = [
        // ---- Category reads ------------------------------------------------
        'list_expense_categories' => [
            'description' => 'List expense categories with filters — status active|inactive, parent category, name/code/description search. Returns name, code, parent, status. Requires expense.manage_categories (the same permission the categories page needs).',
            'parameters' => [
                'status' => ['type' => 'string', 'description' => 'active | inactive'],
                'parent' => ['type' => 'string', 'description' => 'Parent category name/code — "top" lists only top-level categories'],
                'search' => ['type' => 'string', 'description' => 'Name, code, description or parent name fragment'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 20'],
            ],
            'permission' => 'expense.manage_categories',
            'handler' => 't_list_expense_categories',
        ],
        'get_expense_category' => [
            'description' => 'Full detail of ONE expense category by name or code — name, code, parent, description, status, owning branch, child categories, and how many expenses + total spend sit under it. Requires expense.manage_categories.',
            'parameters' => [
                'category' => ['type' => 'string', 'required' => true, 'description' => 'Category name or code, e.g. "Utilities" or "EXP-UTL"'],
            ],
            'permission' => 'expense.manage_categories',
            'handler' => 't_get_expense_category',
        ],

        // ---- Category writes ------------------------------------------------
        'create_expense_category' => [
            'description' => 'Create an expense category — name (required), optional code, parent (another category name/code for a sub-category), description, status active (default) | inactive, branch (omit = your working location; "head office"/"company" = company-level, unrestricted users only). Preview → confirm_token → replayed through the same endpoint as the form. Requires expense.manage_categories.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true, 'description' => 'Category name, e.g. "Utilities"'],
                'code' => ['type' => 'string', 'description' => 'Short code, e.g. "UTL"'],
                'parent' => ['type' => 'string', 'description' => 'Parent category name/code for a sub-category'],
                'description' => ['type' => 'string'],
                'status' => ['type' => 'string', 'description' => 'active (default) | inactive'],
                'branch' => ['type' => 'string', 'description' => 'Owning location name/code — omit for the session working location; "head office"/"company" = company-level'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.manage_categories',
            'handler' => 't_create_expense_category',
        ],
        'update_expense_category' => [
            'description' => 'Edit an expense category — merges the fields you give: name, code, parent (or "none" to clear), description, status active|inactive. Preview → confirm_token → replayed through the same endpoint as the edit form. Requires expense.manage_categories.',
            'parameters' => [
                'category' => ['type' => 'string', 'required' => true, 'description' => 'Category name or code'],
                'name' => ['type' => 'string'],
                'code' => ['type' => 'string'],
                'parent' => ['type' => 'string', 'description' => 'New parent category name/code, or "none" to make it top-level'],
                'description' => ['type' => 'string'],
                'status' => ['type' => 'string', 'description' => 'active | inactive'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.manage_categories',
            'handler' => 't_update_expense_category',
        ],
        'delete_expense_category' => [
            'description' => 'Delete an expense category — refused when any expense uses it or it has child categories (re-assign first). Preview → confirm_token → replayed through the same endpoint as Delete. Requires expense.manage_categories.',
            'parameters' => [
                'category' => ['type' => 'string', 'required' => true, 'description' => 'Category name or code'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.manage_categories',
            'handler' => 't_delete_expense_category',
        ],

        // ---- Expense reads & analytics ---------------------------------------
        'list_expenses' => [
            'description' => 'List expenses with filters — status, payment_status, category, branch, date range, search (number, description, payee, reference). Answers "which expense has how much spent" — returns number, date, category, description, payee, amount, status, payment status. Requires expense.view.',
            'parameters' => [
                'status' => ['type' => 'string', 'description' => 'DRAFT | SUBMITTED | APPROVED | REJECTED | CANCELLED'],
                'payment_status' => ['type' => 'string', 'description' => 'unpaid | partially paid | paid'],
                'category' => ['type' => 'string', 'description' => 'Category name or code'],
                'branch' => ['type' => 'string', 'description' => 'Branch name/code'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — expense date on/after'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — expense date on/before'],
                'search' => ['type' => 'string', 'description' => 'Expense number, description, payee or reference fragment'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 15'],
            ],
            'permission' => 'expense.view',
            'handler' => 't_list_expenses',
        ],
        'get_expense' => [
            'description' => 'Full detail of ONE expense by number (e.g. EXP-2026-00004): date, category, description, payee, supplier, amount, paid/balance, status, creator/approver/canceller, attachments and every recorded payment. Requires expense.view.',
            'parameters' => [
                'expense' => ['type' => 'string', 'required' => true, 'description' => 'Expense number, e.g. "EXP-2026-0004" (a unique fragment works)'],
            ],
            'permission' => 'expense.view',
            'handler' => 't_get_expense',
        ],
        'expenses_summary' => [
            'description' => 'Expense analytics headline — today\'s spend, last 7 days, month-to-date, total paid out and total still owed (approved-but-unpaid balances), with the same filters as list_expenses (category/branch/status/date). Requires expense.view.',
            'parameters' => [
                'category' => ['type' => 'string', 'description' => 'Category name or code'],
                'branch' => ['type' => 'string', 'description' => 'Branch name/code'],
                'status' => ['type' => 'string', 'description' => 'DRAFT | SUBMITTED | APPROVED | REJECTED | CANCELLED'],
                'payment_status' => ['type' => 'string', 'description' => 'unpaid | partially paid | paid'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
            ],
            'permission' => 'expense.view',
            'handler' => 't_expenses_summary',
        ],
        'expense_breakdown' => [
            'description' => 'Spend broken down by expense category (cash-basis — the PAID portions) plus a payroll line, sorted largest first — the exact "which category has how much money spent" report from Profit & Loss. Optional branch + date range. Requires pos_reports.profit_loss.',
            'parameters' => [
                'branch' => ['type' => 'string', 'description' => 'Branch name/code'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
            ],
            'permission' => 'pos_reports.profit_loss',
            'handler' => 't_expense_breakdown',
        ],
        'list_expense_payments' => [
            'description' => 'Every payment recorded against ONE expense — payment number, date, method, amount, account, reference, recorded-by — plus the paid/balance summary. Requires expense.view.',
            'parameters' => [
                'expense' => ['type' => 'string', 'required' => true, 'description' => 'Expense number, e.g. "EXP-2026-0004"'],
            ],
            'permission' => 'expense.view',
            'handler' => 't_list_expense_payments',
        ],

        // ---- Expense lifecycle writes ----------------------------------------
        'create_expense' => [
            'description' => 'Record an expense — the whole New Expense form: expense_date (default today), category (name/code), description (required), amount (required), payee_name and/or supplier (name/code), reference_no, notes, status draft (default) | submitted (sends it for approval). Reusing a reference number trips the duplicate-claim guard — pass confirm_duplicate=true only when it is genuinely a different expense. Payments CANNOT be taken here — the expense must be APPROVED first, then record_expense_payment. Preview → confirm_token → replayed through the same endpoint. Requires expense.create (expense.backdate for past dates).',
            'parameters' => [
                'description' => ['type' => 'string', 'required' => true, 'description' => 'What the expense is for, e.g. "October electricity bill"'],
                'amount' => ['type' => 'number', 'required' => true, 'description' => 'Expense amount'],
                'category' => ['type' => 'string', 'description' => 'Category name or code'],
                'payee' => ['type' => 'string', 'description' => 'Who was paid / who claims (free text)'],
                'supplier' => ['type' => 'string', 'description' => 'Supplier name/code — links the expense to a supplier record'],
                'expense_date' => ['type' => 'string', 'description' => 'Y-m-d, default today — past dates need expense.backdate'],
                'reference_no' => ['type' => 'string', 'description' => 'Receipt/invoice reference — duplicates are flagged'],
                'notes' => ['type' => 'string'],
                'status' => ['type' => 'string', 'description' => 'draft (default) | submitted'],
                'branch' => ['type' => 'string', 'description' => 'Location name/code — omit for the session working location; "head office"/"company" = company-level'],
                'confirm_duplicate' => ['type' => 'boolean', 'description' => 'true only when a duplicate reference_no is intentional'],
                'client_request_id' => ['type' => 'string', 'description' => 'Unique id — reuse on retry so the expense is not duplicated'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.create',
            'handler' => 't_create_expense',
        ],
        'update_expense' => [
            'description' => 'Edit a DRAFT expense — merges the fields you give (date, category, description, amount, payee, supplier, reference, notes). Only the creator can edit unless you hold expense.manage — enforced server-side. Preview → confirm_token → replayed through the same endpoint. Requires expense.edit.',
            'parameters' => [
                'expense' => ['type' => 'string', 'required' => true, 'description' => 'Expense number, e.g. "EXP-2026-0004"'],
                'expense_date' => ['type' => 'string', 'description' => 'Y-m-d'],
                'category' => ['type' => 'string', 'description' => 'Category name/code, or "none" to clear'],
                'description' => ['type' => 'string'],
                'amount' => ['type' => 'number'],
                'payee' => ['type' => 'string'],
                'supplier' => ['type' => 'string', 'description' => 'Supplier name/code, or "none" to unlink'],
                'reference_no' => ['type' => 'string'],
                'notes' => ['type' => 'string'],
                'confirm_duplicate' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.edit',
            'handler' => 't_update_expense',
        ],
        'submit_expense' => [
            'description' => 'Submit a DRAFT expense for approval — moves it to SUBMITTED (creator-only unless expense.manage). Preview → confirm_token → replayed through the same endpoint as Submit. Requires expense.edit.',
            'parameters' => [
                'expense' => ['type' => 'string', 'required' => true, 'description' => 'Expense number'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.edit',
            'handler' => 't_submit_expense',
        ],
        'approve_expense' => [
            'description' => 'Approve a SUBMITTED expense — posts the accrual journal and opens it for payment. You cannot approve your own expense without expense.manage (segregation of duties). Preview → confirm_token → replayed through the same endpoint as Approve. Requires expense.approve.',
            'parameters' => [
                'expense' => ['type' => 'string', 'required' => true, 'description' => 'Expense number'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.approve',
            'handler' => 't_approve_expense',
        ],
        'reject_expense' => [
            'description' => 'Reject a SUBMITTED expense with a reason — the claim dies in place (creator cannot reject their own without expense.manage). Preview → confirm_token → replayed through the same endpoint as Reject. Requires expense.approve.',
            'parameters' => [
                'expense' => ['type' => 'string', 'required' => true, 'description' => 'Expense number'],
                'reason' => ['type' => 'string', 'required' => true, 'description' => 'Why it is being rejected — the claimant sees this'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.approve',
            'handler' => 't_reject_expense',
        ],
        'cancel_expense' => [
            'description' => 'Cancel an expense with a reason — voids its accrual journal; refused once payments exist (reverse them first). Preview → confirm_token → replayed through the same endpoint as Cancel. Requires expense.cancel.',
            'parameters' => [
                'expense' => ['type' => 'string', 'required' => true, 'description' => 'Expense number'],
                'reason' => ['type' => 'string', 'required' => true, 'description' => 'Cancellation reason'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.cancel',
            'handler' => 't_cancel_expense',
        ],
        'record_expense_payment' => [
            'description' => 'Record a payment against an APPROVED expense — methods cash|cash unlinked|bank transfer|cheque|mobile money|card|other; amount capped at the outstanding balance; cash moves through your open register drawer (open one first). Optional date (default today), reference, notes, paid_from, deposit account. Preview → confirm_token → replayed through the same endpoint; the success response carries an EP- payment number. Requires expense.pay.',
            'parameters' => [
                'expense' => ['type' => 'string', 'required' => true, 'description' => 'Expense number, e.g. "EXP-2026-0004"'],
                'amount' => ['type' => 'number', 'required' => true, 'description' => 'Amount to pay — must not exceed the balance due'],
                'method' => ['type' => 'string', 'description' => 'cash (default) | cash unlinked | bank transfer | cheque | mobile money | card | other'],
                'payment_date' => ['type' => 'string', 'description' => 'Y-m-d, default today — past dates need expense.backdate'],
                'paid_from' => ['type' => 'string', 'description' => 'Source of funds text, e.g. "Main till"'],
                'account' => ['type' => 'string', 'description' => 'Deposit account name/number to pay from'],
                'reference_no' => ['type' => 'string'],
                'notes' => ['type' => 'string'],
                'client_request_id' => ['type' => 'string', 'description' => 'Unique id — reuse on retry so the payment is not duplicated'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.pay',
            'handler' => 't_record_expense_payment',
        ],
        'update_expense_payment' => [
            'description' => 'Edit an expense payment — amount (still capped at balance + its own amount), method, date, reference, notes, paid_from, account. Preview → confirm_token → replayed through the same endpoint. Requires expense.pay.',
            'parameters' => [
                'expense' => ['type' => 'string', 'required' => true, 'description' => 'Expense number'],
                'payment' => ['type' => 'string', 'required' => true, 'description' => 'Payment number, e.g. "EP-2026-0003"'],
                'amount' => ['type' => 'number'],
                'method' => ['type' => 'string', 'description' => 'cash | cash unlinked | bank transfer | cheque | mobile money | card | other'],
                'payment_date' => ['type' => 'string', 'description' => 'Y-m-d'],
                'paid_from' => ['type' => 'string'],
                'account' => ['type' => 'string', 'description' => 'Deposit account name/number'],
                'reference_no' => ['type' => 'string'],
                'notes' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.pay',
            'handler' => 't_update_expense_payment',
        ],
        'delete_expense_payment' => [
            'description' => 'Delete an expense payment — the balance re-opens, payment_status recalculates and the accounting journal is voided. Preview → confirm_token → replayed through the same endpoint. Requires expense.pay.',
            'parameters' => [
                'expense' => ['type' => 'string', 'required' => true, 'description' => 'Expense number'],
                'payment' => ['type' => 'string', 'required' => true, 'description' => 'Payment number, e.g. "EP-2026-0003"'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'expense.pay',
            'handler' => 't_delete_expense_payment',
        ],
    ];

    // =====================================================================
    // Category reads
    // =====================================================================

    private function t_list_expense_categories(array $a): array
    {
        $params = array_filter([
            'status' => $this->posCodeList($a['status'] ?? null),
            'search' => $a['search'] ?? null,
            'per_page' => $this->limit($a, 20),
        ], fn ($v) => $v !== null);
        if (($parentRef = trim((string) ($a['parent'] ?? ''))) !== '') {
            if (in_array(mb_strtolower($parentRef), ['top', 'top-level', 'root', 'none'], true)) {
                $params['parent_id'] = 0; // see below — top-level rows carry NULL
            } else {
                $parent = $this->resolveExpenseCategory($parentRef);
                if (! $parent instanceof ExpenseCategory) {
                    return $this->expenseCategoryMiss($parent, $parentRef);
                }
                $params['parent_id'] = $parent->id;
            }
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpenseCategoryController::class)
            ->index(Request::create('/api/expense-categories', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? []);
        if (($params['parent_id'] ?? null) === 0) {
            $rows = $rows->whereNull('parent_id')->values();
        }
        if ($rows->isEmpty()) {
            return ['summary' => 'No expense categories match those filters.'];
        }
        return [
            'summary' => ($body['total'] ?? $rows->count()) . ' expense categor' . (($body['total'] ?? 1) === 1 ? 'y' : 'ies') . ' match.',
            'table' => self::tbl(
                [$this->col('name', 'Name'), $this->col('code', 'Code'), $this->col('parent', 'Parent'),
                    $this->col('status', 'Status')],
                $rows->map(fn ($r) => [
                    'name' => $r['name'],
                    'code' => $r['code'] ?? '—',
                    'parent' => $r['parent']['name'] ?? '—',
                    'status' => $this->posLabel($r['status']),
                ])->all()
            ),
        ];
    }

    private function t_get_expense_category(array $a): array
    {
        $ref = trim((string) ($a['category'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the category — a name or code, e.g. category="Utilities".'];
        }
        $category = $this->resolveExpenseCategory($ref);
        if (! $category instanceof ExpenseCategory) {
            return $this->expenseCategoryMiss($category, $ref);
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpenseCategoryController::class)
            ->show($category));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        // Enrich beyond show(): children + live usage — the "all data" answer.
        $children = $category->children()->orderBy('name')->get(['id', 'name', 'code', 'status']);
        $usage = $category->expenses()->withoutGlobalScopes()
            ->where('company_id', $category->company_id)
            ->where('status', '!=', 'CANCELLED')
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(amount),0) as spend')
            ->first();
        return [
            'summary' => "{$d['name']}" . ($d['code'] ? " ({$d['code']})" : '') . " — {$this->posLabel($d['status'])}"
                . ($d['parent'] ? ", child of {$d['parent']['name']}" : ', top-level')
                . ($d['branch_id'] ? ', owned by ' . (\App\Models\Branch::find($d['branch_id'])?->name ?? 'a branch') : ', company-level')
                . ". " . (int) ($usage->cnt ?? 0) . ' expense(s) worth ' . round((float) ($usage->spend ?? 0), 4) . ' ' . $this->currency()
                . ' filed under it' . ($children->isNotEmpty() ? '; ' . $children->count() . ' sub-categor' . ($children->count() === 1 ? 'y' : 'ies') : '') . '.',
            'data' => [
                'name' => $d['name'], 'code' => $d['code'], 'status' => $this->posLabel($d['status']),
                'parent' => $d['parent']['name'] ?? null,
                'description' => $d['description'],
                'expense_count' => (int) ($usage->cnt ?? 0),
                'total_spend' => round((float) ($usage->spend ?? 0), 4),
                'children' => $children->map(fn ($c) => $c->name)->all(),
            ],
        ];
    }

    // =====================================================================
    // Category writes
    // =====================================================================

    private function t_create_expense_category(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return ['summary' => 'Tell me the category name — e.g. name="Utilities".'];
        }
        $parent = null;
        if (($ref = trim((string) ($a['parent'] ?? ''))) !== '') {
            $parent = $this->resolveExpenseCategory($ref);
            if (! $parent instanceof ExpenseCategory) {
                return $this->expenseCategoryMiss($parent, $ref);
            }
        }
        $status = mb_strtolower(trim((string) ($a['status'] ?? 'active'))) === 'inactive' ? 'inactive' : 'active';

        // Duplicate names in the same scope confuse everyone — flag early.
        $dupe = ExpenseCategory::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->where(fn ($q) => $parent ? $q->where('parent_id', $parent->id) : $q->whereNull('parent_id'))
            ->exists();
        if ($dupe) {
            return ['summary' => "A category named '{$name}' already exists" . ($parent ? " under {$parent->name}" : '') . ' — use get_expense_category on it, or pick a different name.'];
        }

        $payload = array_filter([
            'name' => $name,
            'code' => $a['code'] ?? null,
            'parent_id' => $parent?->id,
            'description' => $a['description'] ?? null,
            'status' => $status,
            'branch_id' => isset($a['branch']) ? $this->branchRefToId((string) $a['branch']) : null,
        ], fn ($v) => $v !== null);
        if (isset($payload['branch_id']) && is_array($payload['branch_id'])) {
            return $payload['branch_id'];
        }

        $scope = 'expcat-create:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_expense_category', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing created yet: {$status} expense category '{$name}'"
                    . (! empty($payload['code']) ? " ({$payload['code']})" : '')
                    . ($parent ? " under {$parent->name}" : ', top-level')
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->expensePending($user, 'create_expense_category', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpenseCategoryController::class)
            ->store(Request::create('/api/expense-categories', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return [
            'summary' => "Expense category '{$d['name']}' created ({$this->posLabel($d['status'])})" . ($parent ? " under {$parent->name}" : '') . '.',
            'data' => ['name' => $d['name'] ?? $name, 'code' => $d['code'] ?? null, 'status' => $this->posLabel($d['status'] ?? $status)],
        ];
    }

    private function t_update_expense_category(array $a, $user): array
    {
        $ref = trim((string) ($a['category'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the category to edit — a name or code.'];
        }
        $category = $this->resolveExpenseCategory($ref);
        if (! $category instanceof ExpenseCategory) {
            return $this->expenseCategoryMiss($category, $ref);
        }

        $changes = [];
        $name = $category->name;
        if (($v = trim((string) ($a['name'] ?? ''))) !== '' && $v !== $category->name) {
            $name = $v;
            $changes[] = "name {$category->name} → {$v}";
        }
        $code = $category->code;
        if (array_key_exists('code', $a)) {
            $code = trim((string) $a['code']) ?: null;
            if ($code !== $category->code) {
                $changes[] = 'code';
            }
        }
        $parentId = $category->parent_id;
        $parentName = $category->parent?->name;
        if (array_key_exists('parent', $a)) {
            $pRef = trim((string) $a['parent']);
            if (in_array(mb_strtolower($pRef), ['none', 'clear', 'remove', 'top'], true)) {
                $parentId = null;
                if ($category->parent_id) {
                    $changes[] = "parent {$parentName} → top-level";
                }
            } elseif ($pRef !== '') {
                $parent = $this->resolveExpenseCategory($pRef);
                if (! $parent instanceof ExpenseCategory) {
                    return $this->expenseCategoryMiss($parent, $pRef);
                }
                if ($parent->id === $category->id) {
                    return ['summary' => 'A category cannot be its own parent.'];
                }
                $parentId = $parent->id;
                if ($parentId !== $category->parent_id) {
                    $changes[] = "parent → {$parent->name}";
                }
            }
        }
        $description = $category->description;
        if (array_key_exists('description', $a)) {
            $v = $a['description'];
            $description = (is_string($v) && in_array(mb_strtolower(trim($v)), ['clear', 'remove', 'none'], true)) ? null : $v;
            if ((string) $description !== (string) $category->description) {
                $changes[] = 'description';
            }
        }
        $status = $category->status;
        if (isset($a['status'])) {
            $status = mb_strtolower(trim((string) $a['status'])) === 'inactive' ? 'inactive' : 'active';
            if ($status !== $category->status) {
                $changes[] = "status {$category->status} → {$status}";
            }
        }
        if (! $changes) {
            return ['summary' => "Nothing to change on '{$category->name}' — the values you gave match what is stored."];
        }

        $payload = [
            'name' => $name, 'code' => $code, 'parent_id' => $parentId,
            'description' => $description, 'status' => $status,
        ];
        $scope = 'expcat-update:' . $category->id . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_expense_category', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing updated yet: '{$category->name}': " . implode(', ', $changes)
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'category' => $category->name,
                    'changes' => $changes,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->expensePending($user, 'update_expense_category', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpenseCategoryController::class)
            ->update(Request::create("/api/expense-categories/{$category->id}", 'PUT', $payload), $category));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Category '{$category->name}' updated — " . implode(', ', $changes) . '.'];
    }

    private function t_delete_expense_category(array $a, $user): array
    {
        $ref = trim((string) ($a['category'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the category to delete — a name or code.'];
        }
        $category = $this->resolveExpenseCategory($ref);
        if (! $category instanceof ExpenseCategory) {
            return $this->expenseCategoryMiss($category, $ref);
        }
        $usage = $category->expenses()->withoutGlobalScopes()->where('company_id', $category->company_id)->count();
        $childCount = $category->children()->count();
        if ($usage > 0 || $childCount > 0) {
            return ['summary' => "Cannot delete '{$category->name}' — "
                . ($usage ? "{$usage} expense(s) are filed under it" : '')
                . ($usage && $childCount ? ' and ' : '')
                . ($childCount ? "it has {$childCount} child categor" . ($childCount === 1 ? 'y' : 'ies') : '')
                . '. Re-assign or remove them first.'];
        }
        $scope = 'expcat-delete:' . $category->id . ':' . $category->updated_at;
        if (! self::confirmTokenValid($a, 'delete_expense_category', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing deleted yet: delete expense category '{$category->name}'"
                    . ($category->code ? " ({$category->code})" : '') . '. It is unused and has no children, so it removes cleanly. '
                    . 'Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'category' => $category->name,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->expensePending($user, 'delete_expense_category', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpenseCategoryController::class)
            ->destroy($category));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Expense category '{$category->name}' deleted."];
    }

    // =====================================================================
    // Expense reads & analytics
    // =====================================================================

    private function t_list_expenses(array $a): array
    {
        $params = $this->expenseFilterParams($a);
        $miss = $this->expenseFilterMiss($a);
        if ($miss) {
            return $miss;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpenseController::class)
            ->index(Request::create('/api/expenses', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = $body['data'] ?? [];
        if (! $rows) {
            return ['summary' => 'No expenses match those filters.'];
        }
        $total = collect($rows)->sum(fn ($r) => (float) $r['amount']);
        return [
            'summary' => ($body['total'] ?? count($rows)) . ' expense(s) match — ' . round($total, 4) . ' ' . $this->currency()
                . ' across this page (filtered total may be higher).',
            'table' => self::tbl(
                [$this->col('number', 'Expense #'), $this->col('date', 'Date', 'date'), $this->col('category', 'Category'),
                    $this->col('description', 'Description'), $this->col('payee', 'Payee'),
                    $this->col('amount', 'Amount', 'currency'), $this->col('status', 'Status'),
                    $this->col('paid', 'Paid', 'currency'), $this->col('pay_status', 'Pay status')],
                collect($rows)->map(fn ($r) => [
                    'number' => $r['expense_number'],
                    'date' => $r['expense_date'],
                    'category' => $r['category']['name'] ?? ($r['category'] ?: '—'),
                    'description' => mb_strimwidth((string) $r['description'], 0, 60, '…'),
                    'payee' => $r['payee_name'] ?? ($r['supplier']['name'] ?? '—'),
                    'amount' => (float) $r['amount'],
                    'status' => $this->posLabel($r['status']),
                    'paid' => (float) $r['amount_paid'],
                    'pay_status' => $this->posLabel($r['payment_status']),
                ])->all()
            ),
            'action' => ['type' => 'navigate', 'key' => 'pos.expenses', 'label' => 'Open Expenses'],
        ];
    }

    private function t_get_expense(array $a): array
    {
        $expense = $this->resolveExpenseOrError($a);
        if (is_array($expense)) {
            return $expense;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpenseController::class)
            ->show($expense));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return [
            'summary' => "{$d['expense_number']} — {$this->posLabel($d['status'])}/{$this->posLabel($d['payment_status'])}, " . (float) $d['amount'] . ' ' . $this->currency()
                . " dated {$d['expense_date']}, " . ($d['category']['name'] ?? ($d['category'] ?: 'uncategorized'))
                . ", payee " . ($d['payee_name'] ?? ($d['supplier']['name'] ?? '—'))
                . ", paid " . (float) $d['amount_paid'] . ', balance ' . (float) $d['balance_due'] . '.',
            'data' => $this->posLabelFields(\Illuminate\Support\Arr::only($d, [
                'expense_number', 'expense_date', 'description', 'reference_no', 'amount',
                'amount_paid', 'balance_due', 'status', 'payment_status', 'notes',
                'rejection_reason', 'cancellation_reason', 'created_at', 'approved_at',
            ]), ['status', 'payment_status']) + [
                'category' => $d['category']['name'] ?? $d['category'],
                'payee' => $d['payee_name'] ?? null,
                'supplier' => $d['supplier']['name'] ?? null,
                'branch' => $d['branch']['name'] ?? null,
                'created_by' => $d['creator']['name'] ?? null,
                'approved_by' => $d['approver']['name'] ?? null,
                'cancelled_by' => $d['canceller']['name'] ?? null,
                'payments' => collect($d['payments'] ?? [])->map(fn ($p) => $this->posLabelFields(
                    \Illuminate\Support\Arr::only($p, ['payment_no', 'payment_date', 'amount', 'payment_method', 'reference_no']),
                    ['payment_method']
                ))->all(),
            ],
        ];
    }

    private function t_expenses_summary(array $a): array
    {
        $params = $this->expenseFilterParams($a);
        $miss = $this->expenseFilterMiss($a);
        if ($miss) {
            return $miss;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpenseController::class)
            ->summary(Request::create('/api/expenses/summary', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $cur = $this->currency();
        return [
            'summary' => 'Expense analytics' . ($this->expenseFilterLabel($a) ? " ({$this->expenseFilterLabel($a)})" : '') . ': today '
                . round($d['todayTotal'], 4) . " {$cur}, last 7 days " . round($d['weekTotal'], 4)
                . ', month-to-date ' . round($d['monthTotal'], 4) . '. Paid out ' . round($d['totalPaid'], 4)
                . ', still owed ' . round($d['totalOutstanding'], 4) . " {$cur}.",
            'data' => $d,
        ];
    }

    private function t_expense_breakdown(array $a): array
    {
        $params = array_filter([
            'date_from' => $a['date_from'] ?? null,
            'date_to' => $a['date_to'] ?? null,
        ], fn ($v) => $v !== null);
        if (($ref = trim((string) ($a['branch'] ?? ''))) !== '') {
            $branchId = $this->branchRefToId($ref);
            if (is_array($branchId)) {
                return $branchId;
            }
            $params['branch_id'] = $branchId;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProfitLossReportController::class)
            ->expenseBreakdown(Request::create('/api/profit-loss-reports/expense-breakdown', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $rows = $d['rows'] ?? [];
        if (! $rows) {
            return ['summary' => 'No expense spend recorded in that period.'];
        }
        return [
            'summary' => 'Spend by category (paid amounts): total ' . round((float) $d['total'], 4) . ' ' . $this->currency()
                . ' across ' . count($rows) . ' bucket(s).',
            'table' => self::tbl(
                [$this->col('category', 'Category'), $this->col('amount', 'Spent', 'currency'),
                    $this->col('count', 'Expenses', 'number'), $this->col('share', '% of total', 'number')],
                collect($rows)->map(fn ($r) => [
                    'category' => $r['category'],
                    'amount' => (float) $r['amount'],
                    'count' => (int) $r['count'],
                    'share' => (float) $d['total'] > 0 ? round((float) $r['amount'] / (float) $d['total'] * 100, 1) : 0,
                ])->all()
            ),
        ];
    }

    private function t_list_expense_payments(array $a): array
    {
        $expense = $this->resolveExpenseOrError($a);
        if (is_array($expense)) {
            return $expense;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpensePaymentController::class)
            ->index($expense));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = $body['data'] ?? [];
        $s = $body['summary'] ?? [];
        return [
            'summary' => count($rows) . ' payment(s) on ' . ($expense->expense_number) . ' — paid '
                . round($s['amount_paid'] ?? 0, 4) . ' of ' . round($s['grand_total'] ?? 0, 4) . ' ' . $this->currency()
                . ', balance ' . round($s['balance_due'] ?? 0, 4) . ' (' . $this->posLabel($s['payment_status'] ?? $expense->payment_status) . ').',
            'table' => self::tbl(
                [$this->col('number', 'Payment #'), $this->col('date', 'Date', 'date'), $this->col('method', 'Method'),
                    $this->col('amount', 'Amount', 'currency'), $this->col('account', 'Account'),
                    $this->col('reference', 'Reference'), $this->col('by', 'Recorded by')],
                collect($rows)->map(fn ($r) => [
                    'number' => $r['payment_no'],
                    'date' => $r['payment_date'],
                    'method' => $this->posLabel($r['payment_method']),
                    'amount' => (float) $r['amount'],
                    'account' => $r['payment_account']['name'] ?? $r['payment_account']['account_number'] ?? '—',
                    'reference' => $r['reference_no'] ?? '—',
                    'by' => $r['creator']['name'] ?? '—',
                ])->all()
            ),
        ];
    }

    // =====================================================================
    // Expense lifecycle writes
    // =====================================================================

    private function t_create_expense(array $a, $user): array
    {
        $description = trim((string) ($a['description'] ?? ''));
        if ($description === '') {
            return ['summary' => 'Tell me what the expense is — e.g. description="October electricity bill", amount=145.50.'];
        }
        $amount = (float) ($a['amount'] ?? 0);
        if ($amount <= 0) {
            return ['summary' => 'Amount must be a positive number — how much was spent?'];
        }

        $category = null;
        if (($ref = trim((string) ($a['category'] ?? ''))) !== '') {
            $category = $this->resolveExpenseCategory($ref);
            if (! $category instanceof ExpenseCategory) {
                return $this->expenseCategoryMiss($category, $ref);
            }
        }
        $supplier = null;
        if (($ref = trim((string) ($a['supplier'] ?? ''))) !== '') {
            $supplier = $this->resolveSupplier($ref, false);
            if (! $supplier instanceof Supplier) {
                return ['summary' => "No active supplier matching '{$ref}'."];
            }
        }
        $status = mb_strtolower(trim((string) ($a['status'] ?? 'draft'))) === 'submitted' ? 'SUBMITTED' : 'DRAFT';
        $expenseDate = trim((string) ($a['expense_date'] ?? '')) ?: now()->toDateString();

        $reqHash = md5($user->id . '|exp|' . $description . '|' . $amount . '|' . $expenseDate . '|'
            . ($category?->id ?? 0) . '|' . ($supplier?->id ?? 0) . '|' . ($a['reference_no'] ?? '') . '|' . $status);
        $payload = [
            'client_request_id' => ($a['client_request_id'] ?? '') !== ''
                ? 'assist-' . substr(trim((string) $a['client_request_id']), 0, 40) . '-' . substr($reqHash, 0, 12)
                : 'assist-exp-' . $reqHash,
            'expense_date' => $expenseDate,
            'category_id' => $category?->id,
            'payee_name' => $a['payee'] ?? null,
            'supplier_id' => $supplier?->id,
            'description' => $description,
            'reference_no' => $a['reference_no'] ?? null,
            'amount' => $amount,
            'notes' => $a['notes'] ?? null,
            'status' => $status,
            'confirm_duplicate_reference' => ! empty($a['confirm_duplicate']),
        ];
        if (isset($a['branch'])) {
            $branchId = $this->branchRefToId((string) $a['branch']);
            if (is_array($branchId)) {
                return $branchId;
            }
            $payload['branch_id'] = $branchId;
        }

        // Same duplicate-claim guard the form shows — surface it BEFORE any
        // preview token so a blind "yes" can never ride an unexamined reuse.
        if (! empty($payload['reference_no']) && empty($payload['confirm_duplicate_reference'])
            && Expense::where('reference_no', $payload['reference_no'])->exists()) {
            $prior = Expense::where('reference_no', $payload['reference_no'])->latest('expense_date')->first();
            return ['summary' => "An expense with reference '{$payload['reference_no']}' already exists"
                . ($prior ? " — {$prior->expense_number}, " . (float) $prior->amount . ' ' . $this->currency() . " on {$prior->expense_date?->toDateString()}" : '')
                . ' — this looks like a duplicate claim. If it is genuinely a different expense, resubmit with confirm_duplicate=true.'];
        }

        $scope = 'exp-create:' . md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        if (! self::confirmTokenValid($a, 'create_expense', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing created yet: {$this->posLabel($status)} expense of " . round($amount, 4) . ' ' . $this->currency()
                    . " on {$expenseDate} — \"{$description}\"" . ($category ? ", category {$category->name}" : '')
                    . ($supplier ? ", supplier {$supplier->name}" : '') . (! empty($a['payee']) ? ", payee {$a['payee']}" : '')
                    . '. ' . ($status === 'SUBMITTED' ? 'It goes straight to the approval queue.' : 'It saves as a draft — submit_expense sends it for approval.')
                    . ' Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'amount' => $amount,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->expensePending($user, 'create_expense', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpenseController::class)
            ->store(Request::create('/api/expenses', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $d = $body['data'] ?? [];
        $replayed = ! empty($body['replayed']);
        return [
            'summary' => ($replayed ? "Already existed — {$d['expense_number']} was created by an earlier identical request (no duplicate). " : '')
                . "Expense {$d['expense_number']} saved ({$this->posLabel($d['status'])}) — " . (float) $d['amount'] . ' ' . $this->currency()
                . ', ' . ($d['category']['name'] ?? ($d['category'] ?: 'uncategorized')) . '. '
                . (($d['status'] ?? '') === 'SUBMITTED' ? 'It awaits approval now.' : 'Draft — submit_expense sends it for approval when ready.'),
            'data' => [
                'expense_number' => $d['expense_number'] ?? null,
                'status' => $this->posLabel($d['status'] ?? ''),
                'amount' => $d['amount'] ?? $amount,
                'replayed' => $replayed,
            ],
            'action' => ['type' => 'navigate', 'key' => 'pos.expenses', 'label' => 'Open Expenses'],
        ];
    }

    private function t_update_expense(array $a, $user): array
    {
        $expense = $this->resolveExpenseOrError($a);
        if (is_array($expense)) {
            return $expense;
        }
        if ($expense->status !== 'DRAFT') {
            return ['summary' => "{$expense->expense_number} is {$this->posLabel($expense->status)} — only draft expenses can be edited."];
        }
        if ((int) $expense->created_by !== (int) $user->id && ! $user->hasPermission('expense.manage')) {
            return ['summary' => "{$expense->expense_number} was created by " . ($expense->creator?->name ?? 'someone else') . ' — only the creator may edit it (or a user with expense.manage).'];
        }

        $changes = [];
        $expenseDate = $expense->expense_date?->toDateString();
        if (($v = trim((string) ($a['expense_date'] ?? ''))) !== '' && $v !== $expenseDate) {
            $expenseDate = $v;
            $changes[] = "date → {$v}";
        }
        $categoryId = $expense->category_id;
        if (array_key_exists('category', $a)) {
            $cRef = trim((string) $a['category']);
            if (in_array(mb_strtolower($cRef), ['none', 'clear', 'remove'], true)) {
                $categoryId = null;
                if ($expense->category_id) {
                    $changes[] = 'category → none';
                }
            } elseif ($cRef !== '') {
                $category = $this->resolveExpenseCategory($cRef);
                if (! $category instanceof ExpenseCategory) {
                    return $this->expenseCategoryMiss($category, $cRef);
                }
                $categoryId = $category->id;
                if ($categoryId !== $expense->category_id) {
                    $changes[] = "category → {$category->name}";
                }
            }
        }
        $supplierId = $expense->supplier_id;
        if (array_key_exists('supplier', $a)) {
            $sRef = trim((string) $a['supplier']);
            if (in_array(mb_strtolower($sRef), ['none', 'clear', 'remove'], true)) {
                $supplierId = null;
                if ($expense->supplier_id) {
                    $changes[] = 'supplier → none';
                }
            } elseif ($sRef !== '') {
                $supplier = $this->resolveSupplier($sRef, false);
                if (! $supplier instanceof Supplier) {
                    return ['summary' => "No active supplier matching '{$sRef}'."];
                }
                $supplierId = $supplier->id;
                if ($supplierId !== $expense->supplier_id) {
                    $changes[] = "supplier → {$supplier->name}";
                }
            }
        }
        $description = $expense->description;
        if (($v = trim((string) ($a['description'] ?? ''))) !== '' && $v !== $expense->description) {
            $description = $v;
            $changes[] = 'description';
        }
        $amount = (float) $expense->amount;
        if (isset($a['amount'])) {
            $amount = (float) $a['amount'];
            if ($amount <= 0) {
                return ['summary' => 'Amount must be a positive number.'];
            }
            if (abs($amount - (float) $expense->amount) > 0.0001) {
                $changes[] = "amount {$expense->amount} → {$amount}";
            }
        }
        $merged = function (string $key, $current) use ($a, &$changes) {
            if (! array_key_exists($key, $a)) {
                return $current;
            }
            $v = $a[$key];
            if (is_string($v) && in_array(mb_strtolower(trim($v)), ['clear', 'remove', 'none'], true)) {
                $v = null;
            }
            if ((string) $v !== (string) $current) {
                $changes[] = $key;
            }
            return $v;
        };
        $payee = $merged('payee', $expense->payee_name);
        $reference = $merged('reference_no', $expense->reference_no);
        $notes = $merged('notes', $expense->notes);
        if (! $changes) {
            return ['summary' => "Nothing to change on {$expense->expense_number} — the values you gave match what is stored."];
        }

        $payload = [
            'expense_date' => $expenseDate,
            'category_id' => $categoryId,
            'payee_name' => $payee,
            'supplier_id' => $supplierId,
            'description' => $description,
            'reference_no' => $reference,
            'amount' => $amount,
            'notes' => $notes,
            'confirm_duplicate_reference' => ! empty($a['confirm_duplicate']),
        ];
        if (! empty($payload['reference_no']) && empty($payload['confirm_duplicate_reference'])
            && Expense::where('reference_no', $payload['reference_no'])->whereKeyNot($expense->id)->exists()) {
            $prior = Expense::where('reference_no', $payload['reference_no'])->whereKeyNot($expense->id)->latest('expense_date')->first();
            return ['summary' => "An expense with reference '{$payload['reference_no']}' already exists"
                . ($prior ? " — {$prior->expense_number}, " . (float) $prior->amount . ' ' . $this->currency() . " on {$prior->expense_date?->toDateString()}" : '')
                . ' — this looks like a duplicate claim. If it is genuinely a different expense, resubmit with confirm_duplicate=true.'];
        }
        $scope = 'exp-update:' . $expense->id . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_expense', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing updated yet: {$expense->expense_number}: " . implode(', ', $changes)
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'expense_number' => $expense->expense_number,
                    'changes' => $changes,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->expensePending($user, 'update_expense', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpenseController::class)
            ->update(Request::create("/api/expenses/{$expense->id}", 'PUT', $payload), $expense));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$expense->expense_number} updated — " . implode(', ', $changes) . '.'];
    }

    private function t_submit_expense(array $a, $user): array
    {
        $expense = $this->resolveExpenseOrError($a);
        if (is_array($expense)) {
            return $expense;
        }
        if ($expense->status !== 'DRAFT') {
            return ['summary' => "{$expense->expense_number} is {$this->posLabel($expense->status)} — only drafts can be submitted."];
        }
        if ((int) $expense->created_by !== (int) $user->id && ! $user->hasPermission('expense.manage')) {
            return ['summary' => 'Only the creator may submit an expense (or a user with expense.manage).'];
        }
        return $this->expenseTransition($a, $user, $expense, 'submit_expense', 'submit',
            fn () => app(\App\Http\Controllers\POSbot\ExpenseController::class)->submit($expense),
            'will go to the approval queue — an approver (not you, if it is yours) then approves or rejects it.',
            'SUBMITTED');
    }

    private function t_approve_expense(array $a, $user): array
    {
        $expense = $this->resolveExpenseOrError($a);
        if (is_array($expense)) {
            return $expense;
        }
        if (! in_array($expense->status, ['SUBMITTED', 'PENDING_APPROVAL'], true)) {
            return ['summary' => $expense->status === 'DRAFT'
                ? "{$expense->expense_number} is still a draft — the creator must submit it first."
                : "{$expense->expense_number} is {$this->posLabel($expense->status)} — nothing to approve."];
        }
        if ((int) $expense->created_by === (int) $user->id && ! $user->hasPermission('expense.manage')) {
            return ['summary' => "You created {$expense->expense_number} — the claimant cannot approve their own expense (segregation of duties). A different approver or expense.manage is required."];
        }
        return $this->expenseTransition($a, $user, $expense, 'approve_expense', 'approve',
            fn () => app(\App\Http\Controllers\POSbot\ExpenseController::class)->approve($expense),
            'will be APPROVED — the accrual journal posts and it can then be paid with record_expense_payment.',
            'APPROVED');
    }

    private function t_reject_expense(array $a, $user): array
    {
        $expense = $this->resolveExpenseOrError($a);
        if (is_array($expense)) {
            return $expense;
        }
        $reason = trim((string) ($a['reason'] ?? ''));
        if ($reason === '') {
            return ['summary' => 'Rejections need a reason the claimant can see — e.g. reason="missing receipt".'];
        }
        if (! in_array($expense->status, ['SUBMITTED', 'PENDING_APPROVAL'], true)) {
            return ['summary' => "{$expense->expense_number} is {$this->posLabel($expense->status)} — only submitted expenses can be rejected."];
        }
        if ((int) $expense->created_by === (int) $user->id && ! $user->hasPermission('expense.manage')) {
            return ['summary' => "You created {$expense->expense_number} — you cannot reject your own expense."];
        }
        $req = Request::create('', 'POST', ['rejection_reason' => $reason]);
        return $this->expenseTransition($a, $user, $expense, 'reject_expense', 'reject',
            fn () => app(\App\Http\Controllers\POSbot\ExpenseController::class)->reject($req, $expense),
            "will be REJECTED with reason \"{$reason}\" — the claim dies in place.",
            'REJECTED');
    }

    private function t_cancel_expense(array $a, $user): array
    {
        $expense = $this->resolveExpenseOrError($a);
        if (is_array($expense)) {
            return $expense;
        }
        $reason = trim((string) ($a['reason'] ?? ''));
        if ($reason === '') {
            return ['summary' => 'Cancelling needs a reason — e.g. reason="entered twice by mistake".'];
        }
        if ($expense->status === 'CANCELLED') {
            return ['summary' => "{$expense->expense_number} is already cancelled."];
        }
        if ((float) $expense->amount_paid > 0) {
            return ['summary' => "{$expense->expense_number} has " . (float) $expense->amount_paid . ' ' . $this->currency()
                . ' in payments — delete those first (delete_expense_payment), then cancel.'];
        }
        $req = Request::create('', 'POST', ['cancellation_reason' => $reason]);
        return $this->expenseTransition($a, $user, $expense, 'cancel_expense', 'cancel',
            fn () => app(\App\Http\Controllers\POSbot\ExpenseController::class)->cancel($req, $expense),
            "will be CANCELLED with reason \"{$reason}\" — its accrual journal is voided and it no longer counts in expense totals.",
            'CANCELLED');
    }

    /**
     * Shared preview→confirm→replay for the no-payload lifecycle transitions
     * (submit/approve/reject/cancel). $effect is the plain-English outcome.
     */
    private function expenseTransition(array $a, $user, Expense $expense, string $tool, string $verb, callable $call, string $effect, string $newStatus): array
    {
        $scope = "exp-{$verb}:" . $expense->id . ':' . $expense->updated_at . ':' . md5($effect);
        if (! self::confirmTokenValid($a, $tool, $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing {$verb}ed yet: {$expense->expense_number} (" . (float) $expense->amount
                    . ' ' . $this->currency() . ', ' . ($expense->category ?? 'uncategorized') . ') ' . $effect
                    . ' Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'expense_number' => $expense->expense_number,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->expensePending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint($call);
        if (is_array($res)) {
            return $res;
        }
        return [
            'summary' => "{$expense->expense_number} is now {$newStatus}.",
            'data' => ['expense_number' => $expense->expense_number, 'status' => $this->posLabel($newStatus)],
            'action' => ['type' => 'navigate', 'key' => 'pos.expenses', 'label' => 'Open Expenses'],
        ];
    }

    // =====================================================================
    // Payments
    // =====================================================================

    private function t_record_expense_payment(array $a, $user): array
    {
        $expense = $this->resolveExpenseOrError($a);
        if (is_array($expense)) {
            return $expense;
        }
        if ($expense->status !== 'APPROVED') {
            return ['summary' => match ($expense->status) {
                'DRAFT' => "{$expense->expense_number} is still a draft — submit and approve it before paying.",
                'SUBMITTED', 'PENDING_APPROVAL' => "{$expense->expense_number} awaits approval — payments open once it is approved.",
                'CANCELLED' => "{$expense->expense_number} is cancelled.",
                'REJECTED' => "{$expense->expense_number} was rejected.",
                default => "Only approved expenses can be paid — {$expense->expense_number} is {$this->posLabel($expense->status)}.",
            }];
        }
        $amount = (float) ($a['amount'] ?? 0);
        if ($amount <= 0) {
            return ['summary' => 'How much are you paying? Amount must be positive.'];
        }
        $balance = (float) $expense->balance_due;
        if ($amount - $balance > 0.0001) {
            return ['summary' => "That exceeds the outstanding balance — {$expense->expense_number} owes " . round($balance, 4) . ' ' . $this->currency() . ', not ' . round($amount, 4) . '.'];
        }
        $method = $this->expensePaymentMethod((string) ($a['method'] ?? 'cash'));
        if ($method === null) {
            return ['summary' => 'Payment method must be cash, cash unlinked, bank transfer, cheque, mobile money, card or other.'];
        }
        [$accountId, $acctErr] = $this->resolvePaymentAccount($a['account'] ?? null, $expense->branch_id);
        if ($acctErr) {
            return ['summary' => $acctErr];
        }
        $paymentDate = trim((string) ($a['payment_date'] ?? '')) ?: now()->toDateString();
        $reqHash = md5($user->id . '|exppay|' . $expense->id . '|' . $amount . '|' . $method . '|' . $paymentDate . '|' . ($a['reference_no'] ?? ''));
        $payload = [
            'client_request_id' => ($a['client_request_id'] ?? '') !== ''
                ? 'assist-' . substr(trim((string) $a['client_request_id']), 0, 40) . '-' . substr($reqHash, 0, 12)
                : 'assist-exppay-' . $reqHash,
            'payment_date' => $paymentDate,
            'amount' => $amount,
            'payment_method' => $method,
            'payment_account_id' => $accountId,
            'paid_from' => $a['paid_from'] ?? null,
            'reference_no' => $a['reference_no'] ?? null,
            'notes' => $a['notes'] ?? null,
        ];
        $scope = 'exppay:' . $expense->id . ':' . $expense->updated_at . ':' . md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        if (! self::confirmTokenValid($a, 'record_expense_payment', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — no payment recorded yet: pay " . round($amount, 4) . ' ' . $this->currency()
                    . " by {$this->posLabel($method)} against {$expense->expense_number} on {$paymentDate} — balance due " . round($balance, 4)
                    . ' → ' . round($balance - $amount, 4)
                    . '. ' . ($method === 'CASH' ? 'Cash goes through your open register drawer. ' : '')
                    . 'Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'expense_number' => $expense->expense_number,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->expensePending($user, 'record_expense_payment', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpensePaymentController::class)
            ->store(Request::create("/api/expenses/{$expense->id}/payments", 'POST', $payload), $expense));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $d = $body['data'] ?? [];
        $replayed = ! empty($body['replayed']);
        $expense->refresh();
        return [
            'summary' => ($replayed ? "Already recorded — {$d['payment_no']} was created by an earlier identical request (no duplicate). " : '')
                . "Payment {$d['payment_no']} recorded — " . (float) $d['amount'] . ' ' . $this->currency() . " {$this->posLabel($method)} on {$expense->expense_number}"
                . '; balance now ' . round((float) $expense->balance_due, 4) . ' (' . $expense->payment_status . ').',
            'data' => ['payment_no' => $d['payment_no'] ?? null, 'balance_due' => (float) $expense->balance_due, 'payment_status' => $this->posLabel($expense->payment_status), 'replayed' => $replayed],
        ];
    }

    private function t_update_expense_payment(array $a, $user): array
    {
        [$expense, $payment, $err] = $this->resolveExpenseAndPayment($a);
        if ($err) {
            return $err;
        }
        if ($expense->status === 'CANCELLED') {
            return ['summary' => "{$expense->expense_number} is cancelled — its payments are locked."];
        }

        $changes = [];
        $amount = (float) $payment->amount;
        if (isset($a['amount'])) {
            $amount = (float) $a['amount'];
            $cap = (float) $expense->balance_due + (float) $payment->amount;
            if ($amount <= 0) {
                return ['summary' => 'Amount must be positive.'];
            }
            if ($amount - $cap > 0.0001) {
                return ['summary' => "That exceeds the outstanding balance — {$payment->payment_no} can be at most " . round($cap, 4) . ' ' . $this->currency() . ' (balance ' . round((float) $expense->balance_due, 4) . ' + its own ' . (float) $payment->amount . ').'];
            }
            if (abs($amount - (float) $payment->amount) > 0.0001) {
                $changes[] = "amount {$payment->amount} → {$amount}";
            }
        }
        $method = $payment->payment_method;
        if (isset($a['method'])) {
            $m = $this->expensePaymentMethod((string) $a['method']);
            if ($m === null) {
                return ['summary' => 'Payment method must be cash, cash unlinked, bank transfer, cheque, mobile money, card or other.'];
            }
            if ($m !== $payment->payment_method) {
                $changes[] = "method {$this->posLabel($payment->payment_method)} → {$this->posLabel($m)}";
            }
            $method = $m;
        }
        $paymentDate = $payment->payment_date?->toDateString();
        if (($v = trim((string) ($a['payment_date'] ?? ''))) !== '' && $v !== $paymentDate) {
            $paymentDate = $v;
            $changes[] = "date → {$v}";
        }
        $accountId = $payment->payment_account_id;
        if (array_key_exists('account', $a)) {
            $ref = trim((string) $a['account']);
            if (in_array(mb_strtolower($ref), ['none', 'clear', 'remove'], true)) {
                $accountId = null;
                $changes[] = 'account → none';
            } elseif ($ref !== '') {
                [$resolved, $acctErr] = $this->resolvePaymentAccount($ref, $expense->branch_id);
                if ($acctErr) {
                    return ['summary' => $acctErr];
                }
                $accountId = $resolved;
                $changes[] = 'account';
            }
        }
        $merged = function (string $key, $current) use ($a, &$changes) {
            if (! array_key_exists($key, $a)) {
                return $current;
            }
            $v = $a[$key];
            if (is_string($v) && in_array(mb_strtolower(trim($v)), ['clear', 'remove', 'none'], true)) {
                $v = null;
            }
            if ((string) $v !== (string) $current) {
                $changes[] = $key;
            }
            return $v;
        };
        $paidFrom = $merged('paid_from', $payment->paid_from);
        $reference = $merged('reference_no', $payment->reference_no);
        $notes = $merged('notes', $payment->notes);
        if (! $changes) {
            return ['summary' => "Nothing to change on {$payment->payment_no} — the values you gave match what is stored."];
        }

        $payload = [
            'payment_date' => $paymentDate,
            'amount' => $amount,
            'payment_method' => $method,
            'payment_account_id' => $accountId,
            'paid_from' => $paidFrom,
            'reference_no' => $reference,
            'notes' => $notes,
        ];
        $scope = 'exppay-upd:' . $payment->id . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_expense_payment', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing updated yet: {$payment->payment_no} on {$expense->expense_number}: " . implode(', ', $changes)
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'payment_no' => $payment->payment_no,
                    'changes' => $changes,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->expensePending($user, 'update_expense_payment', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpensePaymentController::class)
            ->update(Request::create("/api/expenses/{$expense->id}/payments/{$payment->id}", 'PUT', $payload), $expense, $payment));
        if (is_array($res)) {
            return $res;
        }
        $expense->refresh();
        return [
            'summary' => "{$payment->payment_no} updated — " . implode(', ', $changes) . ". Balance now " . round((float) $expense->balance_due, 4) . ' ' . $this->currency() . '.',
            'data' => ['payment_no' => $payment->payment_no, 'balance_due' => (float) $expense->balance_due],
        ];
    }

    private function t_delete_expense_payment(array $a, $user): array
    {
        [$expense, $payment, $err] = $this->resolveExpenseAndPayment($a);
        if ($err) {
            return $err;
        }
        if ($expense->status === 'CANCELLED') {
            return ['summary' => "{$expense->expense_number} is cancelled — its payments are locked."];
        }
        $scope = 'exppay-del:' . $payment->id . ':' . $payment->updated_at;
        if (! self::confirmTokenValid($a, 'delete_expense_payment', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing deleted yet: remove payment {$payment->payment_no} (" . (float) $payment->amount
                    . ' ' . $this->currency() . " {$this->posLabel($payment->payment_method)}) from {$expense->expense_number} — the balance re-opens by that amount and its journal is voided. "
                    . 'Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'payment_no' => $payment->payment_no,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->expensePending($user, 'delete_expense_payment', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ExpensePaymentController::class)
            ->destroy($expense, $payment));
        if (is_array($res)) {
            return $res;
        }
        $expense->refresh();
        return [
            'summary' => "Payment {$payment->payment_no} deleted — {$expense->expense_number} owes " . round((float) $expense->balance_due, 4) . ' ' . $this->currency() . " again ({$this->posLabel($expense->payment_status)}).",
            'data' => ['balance_due' => (float) $expense->balance_due, 'payment_status' => $this->posLabel($expense->payment_status)],
        ];
    }

    // =====================================================================
    // Resolvers & pending-confirmation
    // =====================================================================

    private function expenseFilterParams(array $a): array
    {
        $params = array_filter([
            'status' => $this->posCodeList($a['status'] ?? null),
            'payment_status' => $this->posCodeList($a['payment_status'] ?? null),
            'search' => $a['search'] ?? null,
            'date_from' => $a['date_from'] ?? null,
            'date_to' => $a['date_to'] ?? null,
            'per_page' => $this->limit($a, 15),
        ], fn ($v) => $v !== null);
        if (($ref = trim((string) ($a['category'] ?? ''))) !== '') {
            $category = $this->resolveExpenseCategory($ref);
            if ($category instanceof ExpenseCategory) {
                $params['category_id'] = $category->id;
            }
        }
        if (($ref = trim((string) ($a['branch'] ?? ''))) !== '') {
            $branchId = $this->branchRefToId($ref);
            if (! is_array($branchId)) {
                $params['branch_id'] = $branchId;
            }
        }
        return $params;
    }

    /** Resolution failures as friendly messages for the filter helpers. */
    private function expenseFilterMiss(array $a): ?array
    {
        if (($ref = trim((string) ($a['category'] ?? ''))) !== '' && ! $this->resolveExpenseCategory($ref) instanceof ExpenseCategory) {
            return $this->expenseCategoryMiss($this->resolveExpenseCategory($ref), $ref);
        }
        if (($ref = trim((string) ($a['branch'] ?? ''))) !== '') {
            $branchId = $this->branchRefToId($ref);
            if (is_array($branchId)) {
                return $branchId;
            }
        }
        return null;
    }

    private function expenseFilterLabel(array $a): string
    {
        return collect(['category', 'branch', 'status', 'payment_status', 'date_from', 'date_to'])
            ->map(fn ($k) => isset($a[$k]) ? "{$k}={$a[$k]}" : null)->filter()->implode(', ');
    }

    /** Expense by exact number → unique fragment. Scoped like the index (company + branch). */
    private function resolveExpense(string $ref): Expense|\Illuminate\Support\Collection|null
    {
        $exact = Expense::query()->whereRaw('LOWER(expense_number) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = Expense::query()->where('expense_number', 'like', "%{$ref}%")->orderByDesc('expense_date')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function resolveExpenseOrError(array $a): Expense|array
    {
        $ref = trim((string) ($a['expense'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the expense number — e.g. expense="EXP-2026-0004".'];
        }
        $expense = $this->resolveExpense($ref);
        if (! $expense instanceof Expense) {
            if ($expense instanceof \Illuminate\Support\Collection) {
                return ['summary' => "Several expenses match '{$ref}': " . $expense->map(fn ($e) => "{$e->expense_number} ({$this->posLabel($e->status)})")->implode(', ') . ' — which one?'];
            }
            return ['summary' => "No expense matching '{$ref}' visible to you."];
        }
        return $expense;
    }

    /** [Expense, ExpensePayment, ?errorPayload] */
    private function resolveExpenseAndPayment(array $a): array
    {
        $expense = $this->resolveExpenseOrError($a);
        if (is_array($expense)) {
            return [null, null, $expense];
        }
        $ref = trim((string) ($a['payment'] ?? ''));
        if ($ref === '') {
            return [null, null, ['summary' => 'Give me the payment — e.g. payment="EP-2026-0003". list_expense_payments shows them.']];
        }
        $payment = $expense->payments()
            ->where(fn ($w) => $w->whereRaw('LOWER(payment_no) = ?', [mb_strtolower($ref)])
                ->when(ctype_digit($ref), fn ($x) => $x->orWhere('id', (int) $ref))
                ->orWhere('payment_no', 'like', "%{$ref}%"))
            ->limit(3)->get();
        if ($payment->count() === 1) {
            return [$expense, $payment->first(), null];
        }
        return [null, null, ['summary' => $payment->isEmpty()
            ? "No payment matching '{$ref}' on {$expense->expense_number}."
            : "Several payments match '{$ref}': " . $payment->map(fn ($p) => "{$p->payment_no} ({$p->amount})")->implode(', ') . ' — which one?']];
    }

    /** Category by exact code → exact name → unique fragment (active or inactive — edits need both). */
    private function resolveExpenseCategory(string $ref): ExpenseCategory|\Illuminate\Support\Collection|null
    {
        $exact = ExpenseCategory::query()
            ->where(fn ($w) => $w->whereRaw('LOWER(code) = ?', [mb_strtolower($ref)])
                ->orWhereRaw('LOWER(name) = ?', [mb_strtolower($ref)]))->first();
        if ($exact) {
            return $exact;
        }
        $like = ExpenseCategory::query()
            ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('code', 'like', "%{$ref}%"))
            ->orderBy('name')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function expenseCategoryMiss($hit, string $ref): array
    {
        if ($hit instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several expense categories match '{$ref}': " . $hit->map(fn ($c) => $c->name . ($c->code ? " [{$c->code}]" : ''))->implode(', ') . ' — which one?'];
        }
        return ['summary' => "No expense category matching '{$ref}' — list_expense_categories shows them; create_expense_category makes a new one."];
    }

    /** Branch ref → int | 0 (company-level) | error array. Reuses the transfer-side resolver vocabulary. */
    private function branchRefToId(string $ref): int|array
    {
        if (in_array(mb_strtolower(trim($ref)), self::COMPANY_LEVEL_BRANCH_REFS, true)) {
            return 0;
        }
        $branches = \App\Models\Branch::query()->where('is_active', true)
            ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('code', 'like', "%{$ref}%"))
            ->orderBy('name')->get();
        if ($branches->isEmpty()) {
            return ['summary' => "No active branch matching '{$ref}'."];
        }
        if ($branches->count() > 1) {
            return ['summary' => "Several branches match '{$ref}': " . $branches->map(fn ($b) => $b->name)->implode(', ') . ' — which one?'];
        }
        return (int) $branches->first()->id;
    }

    /** Free-text payment method → controller enum; null when unrecognized. */
    private function expensePaymentMethod(string $raw): ?string
    {
        return match (mb_strtolower(trim($raw))) {
            'cash' => 'CASH',
            'bank', 'bank transfer', 'bank_transfer', 'transfer' => 'BANK_TRANSFER',
            'cheque', 'check', 'cheque_payment' => 'CHEQUE',
            'mobile', 'mobile money', 'mobile_money', 'mpesa', 'm-pesa' => 'MOBILE_MONEY',
            'card', 'credit card', 'debit card' => 'CARD',
            'other' => 'OTHER',
            'cash unlinked', 'cash_unlinked', 'unlinked' => 'CASH_UNLINKED',
            default => null,
        };
    }

    /** Cache a pending write so the confirmation token survives tool-budget trimming on "yes". */
    private function expensePending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-exp-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingExpenseConfirmation($user): ?array
    {
        $pending = Cache::get('assist-exp-pending:' . $user->id . ':' . (int) session('current_company_id'));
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
