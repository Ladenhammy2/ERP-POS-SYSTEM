<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpenseCategory;
use App\Models\POSbot\ExpenseAttachment;
use App\Models\HRMbot\AuditLog;
use App\Support\AccountingPoster;
use App\Support\BackdatePolicy;
use App\Support\Idempotent;
use App\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Support\TableParams;

class ExpenseController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function expenseExportColumns(): array
    {
        return [
            ['key' => 'expense_number', 'label' => __('Expense #')],
            ['key' => 'expense_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'category.name', 'label' => __('Category')],
            ['key' => 'description', 'label' => __('Description')],
            ['key' => 'payee_name', 'label' => __('Payee')],
            ['key' => 'amount', 'label' => __('Amount'), 'format' => 'money'],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'payment_methods', 'label' => __('Payment Methods')],
            ['key' => 'payment_status', 'label' => __('Payment Status')],
            ['key' => 'creator.name', 'label' => __('Added By')],
            ['key' => 'created_at', 'label' => __('Added On'), 'format' => 'datetime'],
        ];
    }

    protected function applyIndexFilters($query, Request $request): void
    {
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('branch_id')) {
            \App\Support\BranchScope::assertCanAccess($request->branch_id);
            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('date_from')) {
            $query->where('expense_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('expense_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('expense_number', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhere('payee_name', 'like', "%{$search}%")
                  ->orWhere('reference_no', 'like', "%{$search}%");
            });
        }
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = Expense::query()
            ->with([
                'category:id,name,code',
                'creator:id,name',
                'approver:id,name',
                'branch:id,name,code',
                'supplier:id,name,code',
                'payments:id,expense_id,payment_method',
            ]);

        $this->applyIndexFilters($query, $request);
        $this->applySort($query, $request, [
            'expense_number' => 'expenses.expense_number',
            'expense_date' => 'expenses.expense_date',
            'amount' => 'expenses.amount',
            'status' => 'expenses.status',
            'payment_status' => 'expenses.payment_status',
            'created_at' => 'expenses.created_at',
        ]);

        if ($resp = $this->maybeExport($request, $query, $this->expenseExportColumns(), 'expenses', 'Expenses')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 50);
        $expenses = $query->paginate($perPage);

        return response()->json($expenses);
    }

    public function summary(Request $request): JsonResponse
    {
        $query = Expense::query();
        $this->applyIndexFilters($query, $request);

        $today = now()->toDateString();
        $weekAgo = now()->subDays(7)->toDateString();
        $monthStart = now()->startOfMonth()->toDateString();

        $row = $query->selectRaw(
            "COALESCE(SUM(CASE WHEN status <> 'CANCELLED' AND expense_date = ? THEN amount ELSE 0 END), 0) as today_total,
             COALESCE(SUM(CASE WHEN status <> 'CANCELLED' AND expense_date >= ? THEN amount ELSE 0 END), 0) as week_total,
             COALESCE(SUM(CASE WHEN status <> 'CANCELLED' AND expense_date >= ? THEN amount ELSE 0 END), 0) as month_total,
             COALESCE(SUM(CASE WHEN status <> 'CANCELLED' THEN amount_paid ELSE 0 END), 0) as total_paid,
             COALESCE(SUM(CASE WHEN status <> 'CANCELLED' THEN balance_due ELSE 0 END), 0) as total_outstanding",
            [$today, $weekAgo, $monthStart]
        )->first();

        return response()->json(['data' => [
            'todayTotal' => (float) ($row->today_total ?? 0),
            'weekTotal' => (float) ($row->week_total ?? 0),
            'monthTotal' => (float) ($row->month_total ?? 0),
            'totalPaid' => (float) ($row->total_paid ?? 0),
            'totalOutstanding' => (float) ($row->total_outstanding ?? 0),
        ]]);
    }

    public function nextExpenseNo(): JsonResponse
    {
        return response()->json(['data' => ['expense_number' => Expense::peekExpenseNo()]]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($existing = Idempotent::existing(Expense::class, $request)) {
            return $this->storeResponse($existing, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'expense_date' => ['required', 'date'],
            'category_id' => ['nullable', \App\Support\TenantRule::existsForBranch('expense_categories')],
            'payee_name' => ['nullable', 'string', 'max:255'],
            'supplier_id' => ['nullable', \App\Support\TenantRule::existsForBranch('suppliers')],
            'description' => ['required', 'string', 'max:2000'],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999.9999'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:DRAFT,SUBMITTED'],
            'confirm_duplicate_reference' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
            // Accepted for shape validation only — always rejected below.
            'initial_payment' => ['nullable', 'array', 'max:50'],
        ]);

        // An expense always lives at a location: submitted branch_id wins
        // ('0' = company-level, unrestricted-gated), else the session pin.
        // Branch-restricted users who resolve to NULL mint an invisible
        // row — Expense hard-narrows, so NULL is unreachable for them.
        $branchId = \App\Support\BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );

        $hasBranches = \App\Models\Branch::where('company_id', session('current_company_id'))
            ->where('is_active', true)
            ->exists();
        if ($hasBranches && $branchId === null && \App\Support\BranchScope::accessibleIds() !== null) {
            return response()->json([
                'message' => __('Select a branch before recording the expense.'),
                'branch_required' => true,
            ], 422);
        }

        // An inline payment here would bypass both the approval gate and the
        // expense.pay permission — payments go through the dedicated payments
        // endpoint once the expense is APPROVED.
        if (! empty($validated['initial_payment'])) {
            return response()->json([
                'message' => __('Payments can only be recorded after the expense is approved — use the payments endpoint.'),
            ], 422);
        }

        BackdatePolicy::assert($validated['expense_date'], 'expense date', 'expense.backdate');

        // Duplicate receipt/reference = likely double reimbursement. Hard-warn;
        // an explicit confirmation flag overrides for legitimate reuse.
        if (! empty($validated['reference_no'])
            && ! $request->boolean('confirm_duplicate_reference')
            && Expense::where('reference_no', $validated['reference_no'])->exists()) {
            return response()->json([
                'message' => __('An expense with reference \':p1\' already exists — confirm this is not a duplicate claim.', ['p1' => $validated['reference_no']]),
                'duplicate_reference' => true,
            ], 422);
        }

        $expenseNumber = Expense::generateExpenseNo();
        $categoryName = null;

        if (!empty($validated['category_id'])) {
            $cat = ExpenseCategory::find($validated['category_id']);
            if ($cat) {
                $categoryName = $cat->name;
            }
        }

        $expense = Idempotent::run($request, Expense::class, fn () => DB::transaction(function () use ($request, $validated, $expenseNumber, $categoryName, $branchId) {
            $expense = Expense::create([
                ...Idempotent::attribute($request),
                'expense_number' => $expenseNumber,
                'branch_id' => $branchId,
                'expense_date' => $validated['expense_date'],
                'category_id' => $validated['category_id'] ?? null,
                'category' => $categoryName,
                'payee_name' => $validated['payee_name'] ?? null,
                'supplier_id' => $validated['supplier_id'] ?? null,
                'description' => $validated['description'],
                'reference_no' => $validated['reference_no'] ?? null,
                'amount' => $validated['amount'],
                'amount_paid' => 0,
                'balance_due' => $validated['amount'],
                'status' => $validated['status'],
                'payment_status' => 'UNPAID',
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $this->logAudit('created', $expense);

            return $expense;
        }));

        return $this->storeResponse($expense, ! $expense->wasRecentlyCreated);
    }

    private function storeResponse(Expense $expense, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => $expense->status === 'SUBMITTED'
                ? 'Expense submitted successfully'
                : 'Expense saved as draft',
            'replayed' => $replayed,
            'data' => $expense->load(['category', 'creator:id,name', 'branch:id,name,code', 'supplier:id,name,code']),
        ], 201);
    }

    public function show(Expense $expense): JsonResponse
    {
        return response()->json([
            'data' => $expense->load([
                'payments.creator:id,name',
                'category:id,name,code',
                'creator:id,name',
                'approver:id,name',
                'canceller:id,name',
                'branch:id,name,code',
                'supplier:id,name,code',
                'attachments.uploader:id,name',
            ]),
        ]);
    }

    public function update(Request $request, Expense $expense): JsonResponse
    {
        // A draft is the creator's claim — nobody else may rewrite the
        // amount or payee. expense.manage is the deliberate bypass.
        if ((int) $expense->created_by !== (int) Auth::id()
            && ! Auth::user()->hasPermission('expense.manage')) {
            return response()->json(['message' => __('Only the creator may edit this expense.')], 403);
        }

        if (!in_array($expense->status, ['DRAFT'], true)) {
            return response()->json(['message' => __('Only draft expenses can be edited')], 422);
        }

        $validated = $request->validate([
            'expense_date' => ['required', 'date'],
            'category_id' => ['nullable', \App\Support\TenantRule::existsForBranch('expense_categories')],
            'payee_name' => ['nullable', 'string', 'max:255'],
            'supplier_id' => ['nullable', \App\Support\TenantRule::existsForBranch('suppliers')],
            'description' => ['required', 'string', 'max:2000'],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999.9999'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'confirm_duplicate_reference' => ['nullable', 'boolean'],
        ]);

        BackdatePolicy::assert($validated['expense_date'], 'expense date', 'expense.backdate');

        if (! empty($validated['reference_no'])
            && ! $request->boolean('confirm_duplicate_reference')
            && Expense::where('reference_no', $validated['reference_no'])
                ->whereKeyNot($expense->id)
                ->exists()) {
            return response()->json([
                'message' => __('An expense with reference \':p1\' already exists — confirm this is not a duplicate claim.', ['p1' => $validated['reference_no']]),
                'duplicate_reference' => true,
            ], 422);
        }

        $categoryName = null;
        if (!empty($validated['category_id'])) {
            $cat = ExpenseCategory::find($validated['category_id']);
            if ($cat) {
                $categoryName = $cat->name;
            }
        }

        DB::transaction(function () use ($validated, $categoryName, $expense) {
            $oldAttributes = $expense->getAttributes();

            $expense->update([
                'expense_date' => $validated['expense_date'],
                'category_id' => $validated['category_id'] ?? null,
                'category' => $categoryName,
                'payee_name' => $validated['payee_name'] ?? null,
                'supplier_id' => $validated['supplier_id'] ?? null,
                'description' => $validated['description'],
                'reference_no' => $validated['reference_no'] ?? null,
                'amount' => $validated['amount'],
                'balance_due' => $validated['amount'] - (float) $expense->amount_paid,
                'notes' => $validated['notes'] ?? null,
            ]);

            // Recompute payment status in case amount changed
            $expense->recomputePaymentStatus();

            $this->logAudit('updated', $expense, $oldAttributes);
        });

        return response()->json([
            'message' => __('Expense updated successfully'),
            'data' => $expense->fresh()->load(['category', 'creator:id,name', 'branch:id,name,code', 'supplier:id,name,code']),
        ]);
    }

    public function submit(Expense $expense): JsonResponse
    {
        // Same rule as update() — submitting sends the expense for
        // approval, so it must be the creator's own document.
        if ((int) $expense->created_by !== (int) Auth::id()
            && ! Auth::user()->hasPermission('expense.manage')) {
            return response()->json(['message' => __('Only the creator may submit this expense.')], 403);
        }

        if ($expense->status !== 'DRAFT') {
            return response()->json(['message' => __('Only draft expenses can be submitted')], 422);
        }

        DB::transaction(function () use ($expense) {
            $expense->update(['status' => 'SUBMITTED']);
            $this->logAudit('submitted', $expense);
        });

        return response()->json([
            'message' => __('Expense submitted for approval'),
            'data' => $expense->fresh(),
        ]);
    }

    public function approve(Expense $expense): JsonResponse
    {
        // Segregation of duties — the approver must not be the expense
        // creator. expense.manage is the deliberate bypass.
        if ((int) $expense->created_by === (int) Auth::id()
            && ! Auth::user()->hasPermission('expense.manage')) {
            return response()->json(['message' => __('You cannot approve an expense you created.')], 422);
        }

        if (!in_array($expense->status, ['SUBMITTED', 'PENDING_APPROVAL'], true)) {
            return response()->json(['message' => __('Only submitted or pending expenses can be approved')], 422);
        }

        // Compare-and-set so two concurrent approvals produce one accrual.
        // Inside the transaction: a failed accrual post or audit write rolls
        // the status flip back too — never APPROVED with no journal/audit.
        $approved = DB::transaction(function () use ($expense) {
            $approved = Expense::whereKey($expense->id)
                ->whereIn('status', ['SUBMITTED', 'PENDING_APPROVAL'])
                ->update([
                    'status' => 'APPROVED',
                    'approved_by' => Auth::id(),
                    'approved_at' => now(),
                    'rejection_reason' => null,
                ]);

            if ($approved === 0) {
                return 0;
            }

            app(AccountingPoster::class)->postExpenseAccrual($expense->fresh());

            $this->logAudit('approved', $expense);

            return 1;
        });

        if ($approved === 0) {
            return response()->json(['message' => __('Only submitted or pending expenses can be approved')], 422);
        }

        return response()->json([
            'message' => __('Expense approved successfully'),
            'data' => $expense->fresh()->load(['approver:id,name']),
        ]);
    }

    public function reject(Request $request, Expense $expense): JsonResponse
    {
        // Segregation of duties — the rejecter must not be the expense
        // creator. expense.manage is the deliberate bypass.
        if ((int) $expense->created_by === (int) Auth::id()
            && ! Auth::user()->hasPermission('expense.manage')) {
            return response()->json(['message' => __('You cannot reject an expense you created.')], 422);
        }

        if (!in_array($expense->status, ['SUBMITTED', 'PENDING_APPROVAL'], true)) {
            return response()->json(['message' => __('Only submitted or pending expenses can be rejected')], 422);
        }

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($expense, $validated) {
            $expense->update([
                'status' => 'REJECTED',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'rejection_reason' => $validated['rejection_reason'],
            ]);

            $this->logAudit('rejected', $expense);
        });

        return response()->json([
            'message' => __('Expense rejected'),
            'data' => $expense->fresh()->load(['approver:id,name']),
        ]);
    }

    public function cancel(Request $request, Expense $expense): JsonResponse
    {
        if ($expense->status === 'CANCELLED') {
            return response()->json(['message' => __('Expense is already cancelled')], 422);
        }

        if ((float) $expense->amount_paid > 0) {
            return response()->json(['message' => __('Cannot cancel an expense with payments. Please reverse the payments first.')], 422);
        }

        $validated = $request->validate([
            'cancellation_reason' => ['required', 'string', 'max:1000'],
        ]);

        // Inside the transaction: a failed journal void or audit write rolls
        // the status flip back too — never CANCELLED with no audit trail.
        $cancelled = DB::transaction(function () use ($expense, $validated) {
            $cancelled = Expense::whereKey($expense->id)
                ->where('status', '!=', 'CANCELLED')
                ->update([
                    'status' => 'CANCELLED',
                    'cancelled_by' => Auth::id(),
                    'cancelled_at' => now(),
                    'cancellation_reason' => $validated['cancellation_reason'],
                ]);

            if ($cancelled === 0) {
                return 0;
            }

            app(AccountingPoster::class)->voidSource('expense', $expense->id, $expense->company_id, "Expense {$expense->expense_number} cancelled");

            $this->logAudit('cancelled', $expense);

            return 1;
        });

        if ($cancelled === 0) {
            return response()->json(['message' => __('Expense is already cancelled')], 422);
        }

        return response()->json([
            'message' => __('Expense cancelled successfully'),
            'data' => $expense->fresh()->load(['canceller:id,name']),
        ]);
    }

    public function pdf(Expense $expense)
    {
        $expense->load([
            'payments.creator:id,name',
            'category:id,name,code',
            'creator:id,name',
            'approver:id,name',
            'canceller:id,name',
            'branch:id,name,code,phone,email,address,city,state',
            'supplier:id,name,code,phone,email',
            'attachments',
        ]);

        $company = Company::find($expense->company_id);
        $branding = $this->resolveCompanyBranding($company);
        $currencyCode = $company?->default_currency_code ?: '';
        $precision = (int) ($company?->default_currency_precision ?? 2);

        $location = $expense->branch ?? ($company ? [
            'name' => $company->name . ' (Head Office)',
            'code' => 'HO',
            'phone' => $company->phone,
            'email' => $company->email,
            'address' => $company->address,
            'city' => $company->city,
            'state' => $company->state,
        ] : null);

        $pdf = Pdf::loadView('expenses.pdf', [
            'expense' => $expense,
            'company' => $company,
            'location' => $location,
            'logoBase64' => $branding['logoBase64'],
            'logoMime' => $branding['logoMime'],
            'currencyCode' => $currencyCode,
            'precision' => $precision,
        ]);

        return $pdf->stream("expense-{$expense->expense_number}.pdf");
    }

    public function uploadAttachment(Request $request, Expense $expense): JsonResponse
    {
        // Evidence freezes once the expense is decided — a swapped receipt
        // after approval would cover a fraudulent claim.
        if (! in_array($expense->status, ['DRAFT', 'SUBMITTED'], true)
            && ! Auth::user()->hasPermission('expense.manage')) {
            return response()->json(['message' => __('Attachments are locked once the expense is decided.')], 422);
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx,txt,csv', 'max:10240'], // 10MB max
        ]);

        $file = $request->file('file');
        $fileName = $file->getClientOriginalName();
        $filePath = $file->store("expenses/{$expense->id}", 'local');
        $fileType = $file->getMimeType();
        $fileSize = $file->getSize();

        try {
            $attachment = DB::transaction(function () use ($expense, $fileName, $filePath, $fileType, $fileSize) {
                $attachment = ExpenseAttachment::create([
                    'expense_id' => $expense->id,
                    'file_name' => $fileName,
                    'file_path' => $filePath,
                    'file_type' => $fileType,
                    'file_size' => $fileSize,
                    'uploaded_by' => Auth::id(),
                ]);

                $this->logAudit('attachment_uploaded', $expense);

                return $attachment;
            });
        } catch (\Throwable $e) {
            // The stored file predates the row — a rolled-back upload must
            // not leave the orphan on disk.
            Storage::disk('local')->delete($filePath);
            throw $e;
        }

        return response()->json([
            'message' => __('Attachment uploaded successfully'),
            'data' => $attachment->load('uploader:id,name'),
        ], 201);
    }

    public function deleteAttachment(Expense $expense, $attachmentId): JsonResponse
    {
        if (! in_array($expense->status, ['DRAFT', 'SUBMITTED'], true)
            && ! Auth::user()->hasPermission('expense.manage')) {
            return response()->json(['message' => __('Attachments are locked once the expense is decided.')], 422);
        }

        $attachment = ExpenseAttachment::where('expense_id', $expense->id)->findOrFail($attachmentId);

        // The file goes only after the row delete commits — deleting it
        // first leaves a rolled-back row pointing at a missing file.
        DB::transaction(function () use ($attachment, $expense) {
            $attachment->delete();

            $this->logAudit('attachment_deleted', $expense);

            DB::afterCommit(fn () => Storage::disk('local')->delete($attachment->file_path));
        });

        return response()->json(['message' => __('Attachment deleted successfully')]);
    }

    public function downloadAttachment(Expense $expense, $attachmentId)
    {
        $attachment = ExpenseAttachment::where('expense_id', $expense->id)->findOrFail($attachmentId);

        if (!Storage::disk('local')->exists($attachment->file_path)) {
            abort(404, __('File not found'));
        }

        return response()->download(
            Storage::disk('local')->path($attachment->file_path),
            $attachment->file_name,
            ['Content-Type' => $attachment->file_type ?: 'application/octet-stream']
        );
    }

    private function resolveCompanyBranding(?Company $company): array
    {
        $logoBase64 = null;
        $logoMime = 'image/png';

        if ($company) {
            [$logoBase64, $logoMime] = $this->loadBrandingAsset(
                $company->getAttributes()['logo_path'] ?? null,
                'logos',
                $logoMime,
            );
        }

        return [
            'logoBase64' => $logoBase64,
            'logoMime' => $logoMime,
        ];
    }

    private function loadBrandingAsset(?string $rawPath, string $folder, string $defaultMime): array
    {
        if (!$rawPath) {
            return [null, $defaultMime];
        }

        $relativePath = $this->normalizeBrandingAssetPath($rawPath, $folder);
        $fullPath = public_path($relativePath);

        if (!file_exists($fullPath)) {
            $fullPath = storage_path('app/public/' . $relativePath);
        }

        if (!file_exists($fullPath)) {
            return [null, $defaultMime];
        }

        $base64 = base64_encode(file_get_contents($fullPath));
        $mime = $defaultMime;
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = finfo_file($finfo, $fullPath);
        finfo_close($finfo);
        if ($detectedMime) {
            $mime = $detectedMime;
        }

        return [$base64, $mime];
    }

    private function normalizeBrandingAssetPath(string $path, string $folder): string
    {
        if (str_starts_with($path, '//')) {
            $path = 'https:' . $path;
        }

        if (filter_var($path, FILTER_VALIDATE_URL)) {
            $path = parse_url($path, PHP_URL_PATH) ?: $path;
        }

        if (preg_match('#(?:^|/)storage/' . preg_quote($folder, '#') . '/(.+)$#', $path, $matches)
            || preg_match('#(?:^|/)' . preg_quote($folder, '#') . '/(.+)$#', $path, $matches)) {
            return $folder . '/' . $matches[1];
        }

        $path = ltrim($path, '/');
        $path = preg_replace('#^storage/#', '', $path);
        $path = preg_replace('#^public/#', '', $path);

        return $path;
    }

    private function logAudit(string $action, Expense $expense, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $expense->company_id ?? session('current_company_id'),
            'branch_id' => $expense->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'expense',
            'action' => $action,
            'subject_type' => 'Expense',
            'subject_id' => $expense->id,
            'subject_name' => $expense->expense_number,
            'description' => "Expense {$expense->expense_number} {$action}",
            'old_values' => $oldValues,
            'new_values' => $expense->fresh()->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
