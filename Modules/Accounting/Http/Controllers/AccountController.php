<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Accounting\Models\Account;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $payload = Cache::remember('lookup:accounts:' . sha1(json_encode([
            'company_id' => (int) session('current_company_id'),
            'branch_id' => session('current_branch_id'),
            'user_id' => (int) Auth::id(),
            'account_type' => $request->input('account_type'),
            'is_active' => $request->filled('is_active') ? $request->boolean('is_active') : null,
            'payment_only' => $request->boolean('payment_only'),
            'branch_filter' => $request->filled('branch_id') ? $request->integer('branch_id') : null,
            'search' => $search,
        ])), now()->addSeconds(60), function () use ($request, $search) {
            $query = Account::query()->with('parent:id,account_number,name');

            if ($request->filled('account_type')) {
                $query->where('account_type', $request->account_type);
            }

            if ($request->filled('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }

            if ($request->boolean('payment_only')) {
                $query->where('is_payment_account', true);
            }

            if ($request->filled('branch_id')) {
                \App\Support\BranchScope::assertCanAccess($request->integer('branch_id'));
                $query->where('branch_id', $request->integer('branch_id'));
            }

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('account_number', 'like', "%{$search}%");
                });
            }

            return ['data' => $query->orderBy('account_number')->get()];
        });

        return response()->json($payload);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'account_number' => [
                'required', 'string', 'max:30',
                Rule::unique('acc_accounts')->where('company_id', $companyId),
            ],
            'name' => ['required', 'string', 'max:255'],
            'account_type' => ['required', Rule::in(['asset', 'liability', 'equity', 'income', 'expense'])],
            'account_sub_type' => ['nullable', 'string', 'max:100'],
            'parent_id' => [
                'nullable',
                Rule::exists('acc_accounts', 'id')->where('company_id', $companyId),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_payment_account' => ['nullable', 'boolean'],
            'bank_account_number' => ['nullable', 'string', 'max:100'],
        ]);

        if (!empty($validated['is_payment_account']) && $validated['account_type'] !== 'asset') {
            return response()->json(['message' => __('Only asset accounts can be payment accounts')], 422);
        }

        $account = Account::create($validated);

        $this->logAudit('created', $account);

        return response()->json([
            'message' => __('Account created successfully'),
            'data' => $account->load('parent:id,account_number,name'),
        ], 201);
    }

    public function update(Request $request, Account $account): JsonResponse
    {
        // Company-level (NULL-branch) accounts are shared masters — only
        // unrestricted users may mutate them; a branch-tagged account
        // additionally requires access to its branch.
        $account->branch_id === null
            ? \App\Support\BranchScope::assertCanViewCompanyLevel()
            : \App\Support\BranchScope::assertCanAccess((int) $account->branch_id);

        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'account_number' => [
                'required', 'string', 'max:30',
                Rule::unique('acc_accounts')->where('company_id', $companyId)->ignore($account->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'account_type' => ['required', Rule::in(['asset', 'liability', 'equity', 'income', 'expense'])],
            'account_sub_type' => ['nullable', 'string', 'max:100'],
            'parent_id' => [
                'nullable',
                Rule::exists('acc_accounts', 'id')->where('company_id', $companyId),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'is_payment_account' => ['nullable', 'boolean'],
            'bank_account_number' => ['nullable', 'string', 'max:100'],
        ]);

        $targetType = $validated['account_type'];
        if (!empty($validated['is_payment_account']) && $targetType !== 'asset') {
            return response()->json(['message' => __('Only asset accounts can be payment accounts')], 422);
        }

        if (!empty($validated['parent_id']) && (int) $validated['parent_id'] === $account->id) {
            return response()->json(['message' => __('An account cannot be its own parent')], 422);
        }

        if ($account->is_system && array_key_exists('is_active', $validated) && !$validated['is_active']) {
            return response()->json(['message' => __('System accounts cannot be deactivated')], 422);
        }

        // Accounts with journal history cannot be reclassified: flipping
        // account_type changes isDebitNormal(), which retroactively
        // reinterprets every posted balance and report that account ever
        // touched. The payment flag is equally dangerous — it changes which
        // account new money lands in while old postings stay put.
        if ($account->journalLines()->exists()) {
            if ($validated['account_type'] !== $account->account_type) {
                return response()->json(['message' => __('Cannot change the type of an account with posted journal history — create a new account and move the balance with a journal entry')], 422);
            }
            if (array_key_exists('is_payment_account', $validated)
                && (bool) $validated['is_payment_account'] !== (bool) $account->is_payment_account) {
                return response()->json(['message' => __('Cannot change the payment flag on an account with posted journal history')], 422);
            }
        }

        $oldAttributes = $account->getAttributes();
        $account->update($validated);

        $this->logAudit('updated', $account, $oldAttributes);

        return response()->json([
            'message' => __('Account updated successfully'),
            'data' => $account->fresh()->load('parent:id,account_number,name'),
        ]);
    }

    public function destroy(Account $account): JsonResponse
    {
        $account->branch_id === null
            ? \App\Support\BranchScope::assertCanViewCompanyLevel()
            : \App\Support\BranchScope::assertCanAccess((int) $account->branch_id);

        if ($account->is_system) {
            return response()->json(['message' => __('System accounts cannot be deleted')], 422);
        }

        if ($account->journalLines()->exists()) {
            return response()->json(['message' => __('Cannot delete an account that has journal entries')], 422);
        }

        if ($account->children()->exists()) {
            return response()->json(['message' => __('Cannot delete an account that has child accounts')], 422);
        }

        $account->delete();

        $this->logAudit('deleted', $account);

        return response()->json(['message' => __('Account deleted successfully')]);
    }

    private function logAudit(string $action, Account $account, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $account->company_id ?? session('current_company_id'),
            'branch_id' => $account->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'accounting_account',
            'action' => $action,
            'subject_type' => 'Account',
            'subject_id' => $account->id,
            'subject_name' => $account->name,
            'description' => "Account {$account->account_number} {$account->name} {$action}",
            'old_values' => $oldValues,
            'new_values' => $account->fresh()?->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
