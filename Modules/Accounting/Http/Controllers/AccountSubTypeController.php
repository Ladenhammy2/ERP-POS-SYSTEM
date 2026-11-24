<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\AccountSubType;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AccountSubTypeController extends Controller
{
    private const TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];

    public function index(Request $request): JsonResponse
    {
        $query = AccountSubType::query();

        if ($request->filled('account_type')) {
            $query->where('account_type', $request->account_type);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $subTypes = $query->orderBy('account_type')->orderBy('name')->get();

        // Accounts reference sub-types by code — count usages in one query.
        $counts = Account::withoutGlobalScopes()
            ->where('company_id', (int) session('current_company_id'))
            ->whereNotNull('account_sub_type')
            ->selectRaw('account_type, account_sub_type, COUNT(*) as n')
            ->groupBy('account_type', 'account_sub_type')
            ->get()
            ->keyBy(fn ($r) => $r->account_type . '|' . $r->account_sub_type);

        $subTypes->each(function ($st) use ($counts) {
            $st->accounts_count = (int) ($counts->get($st->account_type . '|' . $st->code)->n ?? 0);
        });

        return response()->json(['data' => $subTypes]);
    }

    public function store(Request $request): JsonResponse
    {
        // Sub-types are company-level config (no branch column) — same
        // company-level gate as account mappings.
        \App\Support\BranchScope::assertCanViewCompanyLevel();

        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'account_type' => ['required', Rule::in(self::TYPES)],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $code = $this->uniqueCode($validated['name'], $validated['account_type'], $companyId);
        if (!$code) {
            return response()->json(['message' => __('A sub-type with a similar name already exists for this account type.')], 422);
        }

        $subType = AccountSubType::create([
            'code' => $code,
            'name' => $validated['name'],
            'account_type' => $validated['account_type'],
            'description' => $validated['description'] ?? null,
            'is_system' => false,
        ]);

        $this->logAudit('created', $subType);

        return response()->json([
            'message' => __('Account sub-type created successfully'),
            'data' => $subType,
        ], 201);
    }

    public function update(Request $request, AccountSubType $accountSubType): JsonResponse
    {
        \App\Support\BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'account_type' => ['required', Rule::in(self::TYPES)],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if ($accountSubType->is_system && array_key_exists('is_active', $validated) && !$validated['is_active']) {
            return response()->json(['message' => __('System sub-types cannot be deactivated')], 422);
        }

        // code is immutable — it's the value stored on acc_accounts.
        if ($validated['account_type'] !== $accountSubType->account_type && $accountSubType->accountsCount() > 0) {
            return response()->json(['message' => __('Cannot change the account type while accounts still use this sub-type.')], 422);
        }

        $oldAttributes = $accountSubType->getAttributes();
        $accountSubType->update($validated);

        $this->logAudit('updated', $accountSubType, $oldAttributes);

        return response()->json([
            'message' => __('Account sub-type updated successfully'),
            'data' => $accountSubType->fresh(),
        ]);
    }

    public function destroy(AccountSubType $accountSubType): JsonResponse
    {
        \App\Support\BranchScope::assertCanViewCompanyLevel();

        if ($accountSubType->is_system) {
            return response()->json(['message' => __('System sub-types cannot be deleted')], 422);
        }

        if ($accountSubType->accountsCount() > 0) {
            return response()->json(['message' => __('Cannot delete a sub-type assigned to existing accounts.')], 422);
        }

        $accountSubType->delete();

        $this->logAudit('deleted', $accountSubType);

        return response()->json(['message' => __('Account sub-type deleted successfully')]);
    }

    /**
     * Slug from the name, unique per (company, account_type). Returns null
     * when the name slugs to something already taken.
     */
    private function uniqueCode(string $name, string $accountType, int $companyId): ?string
    {
        $code = Str::slug($name, '_');
        if ($code === '') {
            $code = 'sub_type';
        }

        $candidate = $code;
        $i = 2;
        while (
            AccountSubType::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('account_type', $accountType)
                ->where('code', $candidate)
                ->exists()
        ) {
            $candidate = $code . '_' . $i++;
            if ($i > 50) {
                return null;
            }
        }

        return $candidate;
    }

    private function logAudit(string $action, AccountSubType $subType, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $subType->company_id ?? session('current_company_id'),
            'branch_id' => session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'accounting_sub_type',
            'action' => $action,
            'subject_type' => 'AccountSubType',
            'subject_id' => $subType->id,
            'subject_name' => $subType->name,
            'description' => "Account sub-type {$subType->name} ({$subType->account_type}) {$action}",
            'old_values' => $oldValues,
            'new_values' => $subType->fresh()?->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
