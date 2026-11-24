<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Models\Branch;
use App\Models\User;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use App\Support\TableParams;

class BranchController extends Controller
{
    use ExportsTable, SortsTable;

    /**
     * List all branches the current user can access in the current company.
     * Company-level users see all branches; branch-only users see their assigned branches.
     */
    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $user = Auth::user();

        // ?company_id=all → branches across every company the actor can access,
        // each row carrying its company for company→branch tree pickers.
        if ($request->input('company_id') === 'all') {
            return response()->json(['data' => $this->branchesWithinActorAccess($user)]);
        }

        $companyId = session('current_company_id');

        if (!$companyId) {
            return response()->json(['data' => []]);
        }

        if ($user && !$user->isAdmin() && !$user->hasCompanyAccess($companyId)) {
            // Branch-only user: return just their assigned branches.
            $query = $user->branches()
                ->select('branches.*')
                ->where('branches.company_id', $companyId)
                ->where('branches.is_active', true);
        } else {
            // Admin or company-level user: all branches.
            $query = Branch::where('branches.company_id', $companyId);
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('branches.name', 'like', "%{$search}%")
                    ->orWhere('branches.code', 'like', "%{$search}%")
                    ->orWhere('branches.email', 'like', "%{$search}%")
                    ->orWhere('branches.phone', 'like', "%{$search}%")
                    ->orWhere('branches.city', 'like', "%{$search}%");
            });
        }

        if ($request->has('is_active')) {
            $query->where('branches.is_active', $request->boolean('is_active'));
        }

        $isTableRequest = $request->filled('page') || $request->filled('per_page')
            || $request->filled('sort') || $request->filled('export');

        if (! $isTableRequest) {
            return response()->json([
                'data' => $query->orderBy('branches.is_head_office', 'desc')
                    ->orderBy('branches.name')
                    ->get(),
            ]);
        }

        $this->applySort($query, $request, [
            'name' => 'branches.name',
            'code' => 'branches.code',
            'email' => 'branches.email',
            'phone' => 'branches.phone',
            'city' => 'branches.city',
            'is_active' => 'branches.is_active',
            'is_head_office' => 'branches.is_head_office',
        ], 'branches.name', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'branches', 'Branches')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        $paginator = $query->paginate($perPage);
        $this->decorate($paginator->getCollection());

        return response()->json($paginator);
    }

    /**
     * Reference tables for the delete affordance — a branch delete
     * relocates every `branch_id` reference to company-level NULL
     * (nullOnDelete), so the UI must show what moves before confirming.
     * `transfers` is special: `stock_transfers.source/destination_branch_id`
     * are cascadeOnDelete — those rows are destroyed, not relocated.
     */
    private const REFERENCE_TABLES = [
        'employees' => 'employees',
        'departments' => 'departments',
        'customers' => 'customers',
        'suppliers' => 'suppliers',
        'sales' => 'sales',
        'purchases' => 'purchase_orders',
        'payslips' => 'payslips',
        'stock' => 'master_product_stocks',
        'grants' => 'branch_user',
    ];

    public function decorate($branches): void
    {
        $ids = $branches->pluck('id');
        $sessionBranchId = (int) session('current_branch_id');

        // One grouped count per table — no per-branch query fan-out.
        $counts = [];
        foreach (self::REFERENCE_TABLES as $key => $table) {
            $counts[$key] = \Illuminate\Support\Facades\DB::table($table)
                ->whereIn('branch_id', $ids)
                ->groupBy('branch_id')
                ->get(['branch_id', \Illuminate\Support\Facades\DB::raw('COUNT(*) as c')])
                ->pluck('c', 'branch_id');
        }

        // Transfers die on either endpoint — count both sides.
        $transferSrc = \Illuminate\Support\Facades\DB::table('stock_transfers')
            ->whereIn('source_branch_id', $ids)
            ->groupBy('source_branch_id')
            ->get(['source_branch_id', \Illuminate\Support\Facades\DB::raw('COUNT(*) as c')])
            ->pluck('c', 'source_branch_id');
        $transferDst = \Illuminate\Support\Facades\DB::table('stock_transfers')
            ->whereIn('destination_branch_id', $ids)
            ->groupBy('destination_branch_id')
            ->get(['destination_branch_id', \Illuminate\Support\Facades\DB::raw('COUNT(*) as c')])
            ->pluck('c', 'destination_branch_id');
        $transferIds = $transferSrc->keys()->merge($transferDst->keys())->unique();
        $counts['transfers'] = $transferIds->mapWithKeys(fn ($id) => [
            $id => (int) ($transferSrc[$id] ?? 0) + (int) ($transferDst[$id] ?? 0),
        ]);

        $branches->each(function ($branch) use ($counts, $sessionBranchId) {
            $branch->references = array_map(
                fn ($map) => (int) ($map[$branch->id] ?? 0),
                $counts
            );
            $branch->is_current = $branch->id === $sessionBranchId;
        });
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'accessor' => fn($row) => $row->name],
            ['name' => 'code', 'label' => __('Code'), 'accessor' => fn($row) => $row->code],
            ['name' => 'email', 'label' => __('Email'), 'accessor' => fn($row) => $row->email],
            ['name' => 'phone', 'label' => __('Phone'), 'accessor' => fn($row) => $row->phone],
            ['name' => 'city', 'label' => __('City'), 'accessor' => fn($row) => $row->city],
            ['name' => 'is_head_office', 'label' => __('Head Office'), 'accessor' => fn($row) => $row->is_head_office ? 'Yes' : 'No'],
            ['name' => 'is_active', 'label' => __('Status'), 'accessor' => fn($row) => $row->is_active ? 'Active' : 'Inactive'],
        ];
    }

    /**
     * Lightweight search endpoint for autocomplete dropdowns.
     */
    public function search(Request $request): JsonResponse
    {
        // ?company_id= lets filter-style pages pick a company without
        // switching session context — validated against accessible companies.
        $companyId = \App\Support\BranchScope::resolvedCompanyId($request);

        if (!$companyId) {
            return response()->json(['data' => []]);
        }

        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        $user = Auth::user();
        $hasCompanyAccess = $user && ($user->isSuperadmin() || $user->hasCompanyAccess($companyId));

        if ($user && !$hasCompanyAccess) {
            $query = $user->branches()
                ->where('branches.company_id', $companyId)
                ->where('branches.is_active', true);
        } else {
            $query = Branch::where('company_id', $companyId)
                ->where('is_active', true);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        }

        if ($request->filled('exclude_id')) {
            $query->where('id', '!=', $request->input('exclude_id'));
        }

        $branches = $query->orderBy('is_head_office', 'desc')
            ->orderBy('name')
            ->limit($limit)
            ->get(['branches.id', 'branches.name', 'branches.code', 'branches.is_head_office']);

        // Surface a company-level pseudo location (id 0 = branch_id NULL rows)
        // so filter dropdowns can target head-office records. Only users with
        // unrestricted company access may view them — restricted users 403.
        if ($hasCompanyAccess) {
            $companyName = \App\Models\Company::find($companyId)?->name;
            $headOfficeLabel = ($companyName ?: 'Company') . ' (Head Office)';
            if ($search === '' || stripos($headOfficeLabel, $search) !== false) {
                $branches->prepend((object) [
                    'id' => 0,
                    'name' => $headOfficeLabel,
                    'code' => 'HO',
                    'is_head_office' => true,
                ]);
            }
        }

        // Only surface the session branch as current when it actually
        // belongs to the resolved company (it may be another company's
        // branch after a company filter change).
        $currentBranchId = session('current_branch_id');
        if ($currentBranchId && !$branches->contains('id', (int) $currentBranchId)) {
            $currentBranchId = null;
        }

        return response()->json([
            'data' => $branches,
            'has_company_access' => $hasCompanyAccess,
            'current_id' => $currentBranchId,
        ]);
    }

    /**
     * Resolve a single branch by id — used by AsyncSelect pickers to render
     * the label of a pre-selected value. id 0 resolves to the company-level
     * "Head Office" pseudo location (restricted users 403).
     */
    public function show($id): JsonResponse
    {
        $companyId = session('current_company_id');

        if ((int) $id === 0) {
            \App\Support\BranchScope::assertCanViewCompanyLevel();
            $companyName = \App\Models\Company::find($companyId)?->name;

            return response()->json([
                'data' => [
                    'id' => 0,
                    'name' => ($companyName ?: 'Company') . ' (Head Office)',
                    'code' => 'HO',
                    'is_head_office' => true,
                ],
            ]);
        }

        $branch = Branch::where('id', $id)
            ->where('company_id', $companyId)
            ->firstOrFail();

        \App\Support\BranchScope::assertCanAccess($branch->id);

        return response()->json(['data' => $branch]);
    }

    /**
     * Branches across every company the actor can access, each row carrying
     * its company for company→branch tree pickers (e.g. the user form).
     * Company-level companies contribute all branches — including inactive
     * ones, so a picker can show and remove existing grants; restricted
     * companies contribute only the actor's assigned active branches.
     */
    private function branchesWithinActorAccess(User $user)
    {
        if ($user->isSuperadmin()) {
            return Branch::with('company:id,name')
                ->orderBy('is_head_office', 'desc')
                ->orderBy('name')
                ->get();
        }

        $companyIds = $user->companies()->pluck('companies.id');
        $assignedBranchIds = $user->branches()->pluck('branches.id');
        $restrictedCompanyIds = $user->branches()->pluck('branches.company_id')->unique();
        $companyLevelIds = $companyIds->diff($restrictedCompanyIds);

        return Branch::with('company:id,name')
            ->where(function ($q) use ($companyLevelIds, $assignedBranchIds) {
                $q->whereIn('company_id', $companyLevelIds)
                    ->orWhere(function ($q2) use ($assignedBranchIds) {
                        $q2->whereIn('id', $assignedBranchIds)
                            ->where('is_active', true);
                    });
            })
            ->orderBy('is_head_office', 'desc')
            ->orderBy('name')
            ->get();
    }

    /**
     * List branches accessible to the current user (for the sidebar switcher).
     */
    public function accessible(Request $request): JsonResponse
    {
        $user = Auth::user();

        // ?company_id=all → the full company→branch access tree (user form
        // pickers). Same actor-scoped rows as index's all-mode; this route is
        // permission-free because the data never escapes the actor's access.
        if ($request->input('company_id') === 'all') {
            return response()->json(['data' => $this->branchesWithinActorAccess($user)]);
        }

        $companyId = session('current_company_id');

        if (!$companyId) {
            return response()->json(['data' => [], 'has_company_access' => false]);
        }

        $hasCompanyAccess = $user && ($user->isSuperadmin() || $user->hasCompanyAccess($companyId));

        if ($hasCompanyAccess) {
            $branches = Branch::where('company_id', $companyId)
                ->where('is_active', true)
                ->orderBy('is_head_office', 'desc')
                ->orderBy('name')
                ->get();
        } else {
            $branches = $user->branches()
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->orderBy('is_head_office', 'desc')
                ->orderBy('name')
                ->get();
        }

        return response()->json([
            'data' => $branches,
            'has_company_access' => $hasCompanyAccess,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = session('current_company_id');

        if (!$companyId) {
            return response()->json(['message' => __('No company selected')], 400);
        }

        // Minting a location is company-level config: a restricted user's
        // new branch lands outside their assigned slice — invisible to them
        // in every restricted view — while still appearing for everyone
        // else. Same gate as destroy.
        \App\Support\BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate($this->rules());
        $validated['company_id'] = $companyId;

        // Head-office CAS + create + audit atomically — an audit failure
        // must not leave a committed write (#22).
        $branch = \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $companyId) {
            if (!empty($validated['is_head_office'])) {
                Branch::where('company_id', $companyId)->update(['is_head_office' => false]);
            }

            $branch = Branch::create($validated);
            $this->logAudit('created', $branch, null, $branch->getAttributes());

            return $branch;
        });

        return response()->json([
            'message' => __('Branch created successfully'),
            'data' => $branch,
        ], 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $companyId = session('current_company_id');
        $branch = Branch::where('id', $id)
            ->where('company_id', $companyId)
            ->firstOrFail();

        // A restricted branches.edit holder may only touch branches inside
        // their slice — a foreign branch's config is not theirs to rewrite.
        \App\Support\BranchScope::assertCanAccess($branch->id);

        $validated = $request->validate($this->rules($branch));

        // Lifecycle/head-office are company-level levers: is_head_office
        // CAS-clears the flag on every sibling branch, and is_active=false
        // kills the location's pickers company-wide. Restricted actors may
        // edit descriptive fields on their own branches only.
        if (\App\Support\BranchScope::accessibleIds() !== null
            && ((array_key_exists('is_head_office', $validated) && (bool) $validated['is_head_office'] !== (bool) $branch->is_head_office)
                || (array_key_exists('is_active', $validated) && (bool) $validated['is_active'] !== (bool) $branch->is_active))) {
            \App\Support\BranchScope::assertCanViewCompanyLevel();
        }

        // Head-office CAS + update + audit atomically (#22).
        \Illuminate\Support\Facades\DB::transaction(function () use ($branch, $validated) {
            if (!empty($validated['is_head_office']) && !$branch->is_head_office) {
                Branch::where('company_id', $branch->company_id)
                    ->where('id', '!=', $branch->id)
                    ->update(['is_head_office' => false]);
            }

            $oldValues = $branch->getAttributes();
            $branch->update($validated);
            $this->logAudit('updated', $branch, $oldValues, $branch->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Branch updated successfully'),
            'data' => $branch,
        ]);
    }

    public function destroy($id): JsonResponse
    {
        $companyId = session('current_company_id');
        $branch = Branch::where('id', $id)
            ->where('company_id', $companyId)
            ->firstOrFail();

        // Deleting a branch relocates every referencing row to
        // company-level NULL across ~35 tables, destroys stock transfers
        // outright, and strips user grants — that's a company-level
        // decision, so a branch-restricted user must not run it.
        $user = Auth::user();
        if ($user && ! $user->isSuperadmin() && ! $user->isAdmin() && ! $user->hasCompanyAccess($companyId)) {
            return response()->json([
                'message' => __('Only a company-level user can delete a branch.'),
            ], 403);
        }

        $oldValues = $branch->getAttributes();
        $branchName = $branch->name;

        // Delete + audit atomically — the FK layer then does the
        // relocation: nullOnDelete everywhere except stock_transfers
        // (source/destination cascade) and branch_user (grants cascade).
        \Illuminate\Support\Facades\DB::transaction(function () use ($branch, $oldValues, $branchName) {
            $branch->delete();
            $this->logAudit('deleted', null, $oldValues, null, $branchName);
        });

        return response()->json([
            'message' => __('Branch deleted successfully'),
        ]);
    }

    public function switch($id): JsonResponse
    {
        $branch = Branch::find($id);

        if (!$branch) {
            return response()->json(['message' => __('Branch not found')], 404);
        }

        $companyId = session('current_company_id');

        if ($branch->company_id != $companyId) {
            return response()->json(['message' => __('Branch does not belong to current company')], 403);
        }

        // Check user has access to this branch. hasCompanyAccess already
        // covers superadmins and unrestricted members — a branch-RESTRICTED
        // admin must not skip the check (isAdmin is a global role, not a
        // company-scope override).
        $user = Auth::user();
        if ($user && !$user->hasCompanyAccess($companyId)) {
            $accessible = $user->accessibleBranchIds($companyId);
            if (is_array($accessible) && !in_array($branch->id, $accessible)) {
                return response()->json(['message' => __('You do not have access to this branch')], 403);
            }
        }

        session(['current_branch_id' => $id]);

        $this->logAudit('updated', $branch, null, null, null, "Switched to branch \"{$branch->name}\"");

        return response()->json([
            'message' => __('Switched to ') . $branch->name,
            'data' => $branch,
        ]);
    }

    public function current(): JsonResponse
    {
        $branchId = session('current_branch_id');
        $branch = $branchId ? Branch::find($branchId) : null;

        if (!$branch) {
            session()->forget('current_branch_id');
        }

        return response()->json(['data' => $branch]);
    }

    public function clear(): JsonResponse
    {
        session()->forget('current_branch_id');

        return response()->json([
            'message' => __('Branch filter cleared'),
        ]);
    }

    private function rules(?Branch $branch = null): array
    {
        // Per-company unique code — mirrors the DB's
        // unique(company_id, code) so a duplicate is a clean 422 instead
        // of a SQLSTATE 23000 500. NULL codes are exempt (index treats
        // them as distinct), matching the nullable column.
        $codeRule = \App\Support\TenantRule::unique('branches', 'code');
        if ($branch) {
            $codeRule->ignore($branch->id);
        }

        return [
            'name' => 'required|string|max:255',
            'code' => ['nullable', 'string', 'max:50', $codeRule],
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'is_head_office' => 'boolean',
            'is_active' => 'boolean',
            'description' => 'nullable|string|max:2000',
        ];
    }

    private function logAudit(string $action, ?Branch $branch, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $customDescription = null): void
    {
        AuditLog::create([
            'company_id' => $branch?->company_id ?? session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'settings',
            'action' => $action,
            'subject_type' => 'Branch',
            'subject_id' => $branch?->id,
            'subject_name' => $subjectName ?? ($branch?->name ?? null),
            'description' => $customDescription ?? $this->buildDescription($action, $branch?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $branchName): string
    {
        $name = $branchName ?? 'Unknown branch';

        return match ($action) {
            'created' => "Created branch \"{$name}\"",
            'updated' => "Updated branch \"{$name}\"",
            'deleted' => "Deleted branch \"{$name}\"",
            default => "{$action} branch \"{$name}\"",
        };
    }
}
