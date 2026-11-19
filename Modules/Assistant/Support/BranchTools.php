<?php

namespace Modules\Assistant\Support;

use App\Http\Controllers\BranchController;
use App\Models\Branch;
use App\Support\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

trait BranchTools
{
    // The form/rules allowlist — company_id is deliberately absent: a
    // branch may never be re-tenanted through chat.
    private const BRANCH_FIELDS = [
        'name', 'code', 'email', 'phone', 'address', 'city', 'state',
        'postal_code', 'country', 'is_head_office', 'is_active', 'description',
    ];

    private const RELOCATED_REFS = [
        'employees' => 'employees', 'departments' => 'departments',
        'customers' => 'customers', 'suppliers' => 'suppliers',
        'sales' => 'sales', 'purchases' => 'purchase orders',
        'payslips' => 'payslips', 'stock' => 'stock rows',
    ];

    private const DESTROYED_REFS = [
        'transfers' => 'stock transfers', 'grants' => 'user branch grants',
    ];

    private const BRANCH_TOOLS = [
        'branches_list' => [
            'description' => 'The Branches page: branches of YOUR ACTIVE company, exactly as the table shows them — company-level users see all branches; branch-restricted users see only their assigned active slice. Columns: name (+Head Office badge), code, email, phone, city, Active/Inactive, the current-branch flag, and per-branch reference counts used by the delete warning (employees, departments, customers, suppliers, sales, purchase orders, payslips, stock, transfers, grants).',
            'parameters' => ['search' => ['type' => 'string'], 'status' => ['type' => 'string', 'enum' => ['all', 'active', 'inactive']],
                'sort' => ['type' => 'string', 'enum' => ['name', 'code', 'email', 'phone', 'city', 'is_active', 'is_head_office']],
                'dir' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer']],
            'permission' => 'branches.view', 'handler' => 't_branches_list',
        ],
        'get_branch' => [
            'description' => 'One branch of the active company by target_branch_id, exact name or code — or omit all three for YOUR current session branch. Full profile, head-office flag, the reference counts behind the delete warning, and whether you may edit it, change its lifecycle flags, delete it or switch to it.',
            'parameters' => ['target_branch_id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'code' => ['type' => 'string']],
            'permission' => 'branches.view', 'handler' => 't_get_branch',
        ],
        'switch_branch' => [
            'description' => 'Pin a branch as YOUR working location — subsequent answers scope to it (documents, stock, staff views narrow to that branch; company-level rows stay visible where the page allows). Any signed-in user may switch, but only to a branch they can access: company-level users pick any branch of the company, restricted users only their assigned ones. Preview + explicit confirmation + confirm_token.',
            'parameters' => ['target_branch_id' => ['type' => 'integer', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => null, 'handler' => 't_switch_branch',
        ],
        'clear_branch' => [
            'description' => 'Clear your pinned branch — the sidebar\'s "All branches" view: back to the union of every branch you may access in the active company. Instantly reversible by switching again.',
            'parameters' => [],
            'permission' => null, 'handler' => 't_clear_branch',
        ],
        'create_branch' => [
            'description' => 'Create a branch in the ACTIVE company — needs branches.create AND company-level access (a restricted user\'s new branch would land outside their own slice). Required: name. Optional fields: code (unique per company), email, phone, address, city, state, postal_code, country, is_head_office (atomically unseats the current head office), is_active, description. Preview + explicit confirmation + confirm_token.',
            'parameters' => ['name' => ['type' => 'string', 'required' => true],
                'fields' => ['type' => 'object', 'description' => 'Optional branch fields: code, email, phone, address, city, state, postal_code, country, is_head_office, is_active, description.'],
                'confirm_token' => ['type' => 'string']],
            'permission' => 'branches.create', 'handler' => 't_create_branch',
        ],
        'update_branch' => [
            'description' => 'Edit a branch of the active company — needs branches.edit; restricted users may only touch branches inside their slice and may NOT change is_head_office or is_active (those are company-level levers). Pass the target and a changes object with only the fields to change. Preview shows old→new; then explicit confirmation + confirm_token.',
            'parameters' => ['target_branch_id' => ['type' => 'integer', 'required' => true],
                'changes' => ['type' => 'object', 'required' => true],
                'confirm_token' => ['type' => 'string']],
            'permission' => 'branches.edit', 'handler' => 't_update_branch',
        ],
        'delete_branch' => [
            'description' => 'Delete a branch — needs branches.delete AND company-level access. Records are NOT destroyed: employees, departments, customers, suppliers, sales, purchase orders, payslips and stock rows relocate to company level (branch_id NULL — branch-restricted users lose sight of them). Only stock transfers and user branch grants are permanently removed. Your CURRENT branch cannot be deleted (switch first). Requires confirm_name matching the exact branch name + confirm_token.',
            'parameters' => ['target_branch_id' => ['type' => 'integer', 'required' => true],
                'confirm_name' => ['type' => 'string', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'branches.delete', 'handler' => 't_delete_branch',
        ],
        'get_branches_guide' => [
            'description' => 'Complete Branches page guide: the company-scoped table and restricted slice, columns and Head Office badge, unique code, active/inactive semantics, head-office CAS, create/edit rules for restricted users, the delete relocation warning (records move to company level, transfers and grants die), the type-name gate, current-branch protection, the sidebar branch picker, the branch_id=0 Head Office pseudo-location, and real exports.',
            'parameters' => [],
            'permission' => null, 'handler' => 't_get_branches_guide',
        ],
    ];

    private function branchRequest(string $method, string $uri, array $payload = []): Request
    {
        $request = Request::create($uri, $method, $payload);
        $request->setLaravelSession(request()->hasSession() ? request()->session() : app('session')->driver());
        return $request;
    }

    private function callBranchController(callable $call): array
    {
        try {
            $response = $call();
            $body = $response->getData(true);
            return [$response->getStatusCode() < 400 ? 'summary' : 'error' => $body['message'] ?? 'Branch operation failed.', 'data' => Arr::except($body, ['data'])];
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ['error' => 'Validation failed: '.implode(' ', array_map(fn ($m) => implode(' ', $m), $e->errors()))];
        } catch (HttpException $e) {
            return ['error' => $e->getMessage() ?: 'Forbidden.'];
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return ['error' => 'Branch not found in the active company.'];
        }
    }

    private function t_branches_list(array $a, $actor): array
    {
        $v = Validator::make($a, [
            'search' => 'sometimes|string|max:200',
            'status' => 'sometimes|in:all,active,inactive',
            'sort' => 'sometimes|in:name,code,email,phone,city,is_active,is_head_office',
            'dir' => 'sometimes|in:asc,desc',
            'page' => 'sometimes|integer|min:1|max:100000',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ])->validate();

        $params = ['page' => (int) ($v['page'] ?? 1), 'per_page' => min(max((int) ($v['per_page'] ?? 25), 1), 100),
            'sort' => $v['sort'] ?? 'name', 'dir' => $v['dir'] ?? 'asc'];
        if (! empty($v['search'])) $params['search'] = $v['search'];
        if (($v['status'] ?? 'all') !== 'all') $params['is_active'] = $v['status'] === 'active' ? '1' : '0';

        try {
            $body = app(BranchController::class)->index(
                $this->branchRequest('GET', '/api/branches', $params))->getData(true);
        } catch (HttpException $e) {
            return ['error' => $e->getMessage() ?: 'Forbidden.'];
        }
        $rows = collect($body['data'] ?? []);
        $restricted = BranchScope::accessibleIds() !== null;
        return ['summary' => $body['total'].' branches in your active company'
            .($restricted ? ' — you are branch-restricted, so this is only your assigned active slice' : '').'.',
            'data' => Arr::except($body, 'data'),
            'table' => ['columns' => ['id', 'name', 'code', 'email', 'phone', 'city', 'is_head_office', 'is_active', 'is_current', 'references'],
                'rows' => $rows->map(fn ($b) => Arr::only($b, ['id', 'name', 'code', 'email', 'phone', 'city', 'is_head_office', 'is_active', 'is_current', 'references']))->all()]];
    }

    private function findBranchInCompany(?int $id, ?string $name, ?string $code): ?Branch
    {
        $q = Branch::where('company_id', (int) session('current_company_id'));
        if ($id) return $q->find($id);
        if ($name) return $q->where('name', $name)->first();
        if ($code) return $q->where('code', $code)->first();
        return null;
    }

    private function t_get_branch(array $a, $actor): array
    {
        $v = Validator::make($a, ['target_branch_id' => 'sometimes|integer|min:1',
            'name' => 'sometimes|string|max:255', 'code' => 'sometimes|string|max:50'])->validate();

        if (empty($v['target_branch_id']) && empty($v['name']) && empty($v['code'])) {
            $current = app(BranchController::class)->current()->getData(true)['data'] ?? null;
            if (! $current) {
                return ['summary' => 'No branch is pinned — you are viewing all your accessible branches (the "All branches" sidebar option).',
                    'data' => ['current_branch' => null, 'company_level_view' => BranchScope::accessibleIds() === null]];
            }
            $branch = $this->findBranchInCompany((int) $current['id'], null, null);
        } else {
            $branch = $this->findBranchInCompany($v['target_branch_id'] ?? null, $v['name'] ?? null, $v['code'] ?? null);
            if (! $branch) return ['error' => 'Branch not found in the active company — resolve its id from branches_list first.'];
        }

        try {
            BranchScope::assertCanAccess($branch->id);
        } catch (HttpException $e) {
            return ['error' => $e->getMessage()];
        }

        app(BranchController::class)->decorate(collect([$branch]));
        $restricted = BranchScope::accessibleIds() !== null;
        $data = $branch->toArray() + ['references' => $branch->references, 'is_current' => $branch->is_current];
        $data['editable_by_you'] = $actor->hasPermission('branches.edit');
        $data['lifecycle_locked_for_you'] = $restricted; // is_head_office/is_active changes need company-level access
        $data['deletable_by_you'] = $actor->hasPermission('branches.delete') && ! $restricted && ! $data['is_current'];
        $data['switchable_to'] = ! $data['is_current'];
        return ['summary' => "{$branch->name} — ".($branch->is_active ? 'Active' : 'Inactive')
            .($branch->is_head_office ? ', Head Office' : '')
            .($data['is_current'] ? ', your current branch' : '')
            .'. '.array_sum((array) $branch->references).' records reference it.',
            'data' => $data];
    }

    private function t_switch_branch(array $a, $actor): array
    {
        $id = filter_var($a['target_branch_id'] ?? null, FILTER_VALIDATE_INT);
        if (! $id) return ['error' => 'target_branch_id is required — resolve it from branches_list first.'];
        if ((int) session('current_branch_id') === $id) return ['error' => 'That IS your current branch — nothing to switch.'];
        $target = $this->findBranchInCompany($id, null, null);
        if (! $target) return ['error' => 'Branch not found in the active company — branch scope does not cross the tenant boundary.'];
        try {
            BranchScope::assertCanAccess($id);
        } catch (HttpException $e) {
            return ['error' => $e->getMessage().' — it is outside your assigned branches.'];
        }
        $scope = self::branchFingerprint($actor, ['switch', $id], $target);
        if (! self::confirmTokenValid($a, 'switch_branch', $scope, $actor)) {
            return ['summary' => "Pin '{$target->name}' as your working branch"
                .($target->is_active ? '' : ' — note it is INACTIVE').'? '
                .(Branch::find((int) session('current_branch_id'))?->name
                    ? 'It replaces the current pin.' : 'You are currently on "All branches".')
                .' Subsequent answers scope to '.$target->name.'. Ask for explicit confirmation.',
                'data' => $this->branchMutationPending($actor, 'switch_branch', ['branch_id' => $id, 'target' => $target->name], $scope)];
        }
        return $this->callBranchController(fn () => app(BranchController::class)->switch($id));
    }

    private function t_clear_branch(array $a, $actor): array
    {
        if (! session('current_branch_id')) {
            return ['summary' => 'No branch is pinned — you are already on "All branches".'];
        }
        $res = $this->callBranchController(fn () => app(BranchController::class)->clear());
        if (! isset($res['error'])) {
            $res['data'] = ['scope' => BranchScope::accessibleIds() === null
                ? 'All branches of the company' : 'All your assigned branches'];
        }
        return $res;
    }

    private function t_create_branch(array $a, $actor): array
    {
        if (BranchScope::accessibleIds() !== null) {
            return ['error' => 'Creating a branch is company-level configuration — your account is branch-restricted, and a new branch would land outside your own slice. Ask a company-level user.'];
        }
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') return ['error' => 'name is required for the new branch.'];
        $extra = $a['fields'] ?? [];
        if (! is_array($extra)) return ['error' => 'fields must be an object of branch fields.'];
        unset($extra['name']);
        if ($bad = array_diff(array_keys($extra), self::BRANCH_FIELDS)) {
            return ['error' => 'Not branch fields: '.implode(', ', $bad).'. Allowed: '.implode(', ', self::BRANCH_FIELDS).'.'];
        }
        $payload = ['name' => $name] + $extra;
        $scope = self::branchFingerprint($actor, ['create', $payload]);
        if (! self::confirmTokenValid($a, 'create_branch', $scope, $actor)) {
            $summary = "Review the new branch '{$name}', then ask for explicit confirmation."
                .(! empty($payload['is_head_office']) ? ' Marking it Head Office atomically unseats the current head office — only one exists per company.' : '');
            return ['summary' => $summary,
                'data' => $this->branchMutationPending($actor, 'create_branch', ['create' => $payload], $scope)];
        }
        return $this->callBranchController(fn () => app(BranchController::class)->store(
            $this->branchRequest('POST', '/api/branches', $payload)));
    }

    private function t_update_branch(array $a, $actor): array
    {
        $id = filter_var($a['target_branch_id'] ?? null, FILTER_VALIDATE_INT);
        $target = $id ? $this->findBranchInCompany($id, null, null) : null;
        if (! $target) return ['error' => 'Branch not found in the active company — resolve its id from branches_list first.'];
        try {
            BranchScope::assertCanAccess($id);
        } catch (HttpException $e) {
            return ['error' => $e->getMessage().' — a restricted user may only edit branches inside their slice.'];
        }
        $changes = $a['changes'] ?? [];
        if (! is_array($changes) || $changes === []) return ['error' => 'changes must be a non-empty object of branch fields.'];
        if ($bad = array_diff(array_keys($changes), self::BRANCH_FIELDS)) {
            return ['error' => 'Not editable branch fields: '.implode(', ', $bad).'. Allowed: '.implode(', ', self::BRANCH_FIELDS).'. company_id can never change — a branch belongs to one tenant for life.'];
        }
        $diff = [];
        foreach ($changes as $k => $val) {
            $old = $target->{$k};
            if (in_array($k, ['is_head_office', 'is_active'], true)) $val = (bool) $val;
            if ($old !== $val) $diff[$k] = ['old' => $old, 'new' => $val];
        }
        if (! $diff) return ['error' => 'Nothing would change — every value in changes already matches the branch.'];
        if (BranchScope::accessibleIds() !== null && (isset($diff['is_head_office']) || isset($diff['is_active']))) {
            return ['error' => 'is_head_office and is_active are company-level levers — a branch-restricted account may edit descriptive fields only. Ask a company-level user.'];
        }
        $scope = self::branchFingerprint($actor, ['update', $id, $diff], $target);
        if (! self::confirmTokenValid($a, 'update_branch', $scope, $actor)) {
            return ['summary' => "Review changes to '{$target->name}': "
                .implode('; ', array_map(fn ($k, $d) => "{$k}: ".var_export($d['old'], true).' → '.var_export($d['new'], true), array_keys($diff), $diff))
                .(isset($diff['is_head_office']) && $diff['is_head_office']['new'] ? '. Setting Head Office unseats the current one.' : '')
                .(isset($diff['is_active']) && ! $diff['is_active']['new'] ? '. Deactivating removes it from every picker company-wide; history is kept.' : '')
                .' Ask for explicit confirmation.',
                'data' => $this->branchMutationPending($actor, 'update_branch', ['branch_id' => $id, 'changes' => $diff], $scope)];
        }
        // The real form always submits the complete record — PUT validates
        // name as required — so send merged state, not just the diff.
        $payload = array_merge($target->only(self::BRANCH_FIELDS), $changes);
        return $this->callBranchController(fn () => app(BranchController::class)->update(
            $this->branchRequest('PUT', "/api/branches/{$id}", $payload), $id));
    }

    private function t_delete_branch(array $a, $actor): array
    {
        if (BranchScope::accessibleIds() !== null) {
            return ['error' => 'Only a company-level user can delete a branch — it relocates records across the whole company, not just your slice.'];
        }
        $id = filter_var($a['target_branch_id'] ?? null, FILTER_VALIDATE_INT);
        $target = $id ? $this->findBranchInCompany($id, null, null) : null;
        if (! $target) return ['error' => 'Branch not found in the active company — resolve its id from branches_list first.'];
        if ((int) session('current_branch_id') === $target->id) {
            return ['error' => "You cannot delete '{$target->name}' while it is your pinned branch — switch to another branch (or All branches) first, the same rule the page's disabled button enforces."];
        }
        if (($a['confirm_name'] ?? '') !== $target->name) {
            return ['error' => "confirm_name must be exactly \"{$target->name}\" — the same type-the-name gate the page uses."];
        }
        app(BranchController::class)->decorate(collect([$target]));
        $refs = (array) $target->references;
        $scope = self::branchFingerprint($actor, ['delete', $id, $refs], $target);
        if (! self::confirmTokenValid($a, 'delete_branch', $scope, $actor)) {
            $relocated = collect($refs)->only(array_keys(self::RELOCATED_REFS))->filter()
                ->map(fn ($n, $k) => "{$n} ".self::RELOCATED_REFS[$k])->values();
            $destroyed = collect($refs)->only(array_keys(self::DESTROYED_REFS))->filter()
                ->map(fn ($n, $k) => "{$n} ".self::DESTROYED_REFS[$k])->values();
            return ['summary' => "Deleting '{$target->name}' keeps its records but relocates them to company level — branch-restricted users lose sight of them."
                .($relocated->isNotEmpty() ? ' Moved to company level: '.$relocated->implode(', ').'.' : '')
                .($destroyed->isNotEmpty() ? ' Permanently deleted: '.$destroyed->implode(', ').'.' : ' No transfers or user grants will be destroyed.')
                .' Ask for explicit confirmation.',
                'data' => $this->branchMutationPending($actor, 'delete_branch', ['branch_id' => $id, 'name' => $target->name, 'references' => $refs], $scope)];
        }
        return $this->callBranchController(fn () => app(BranchController::class)->destroy($id));
    }

    private function t_get_branches_guide(array $a, $actor): array
    {
        return array_filter(['summary' => 'Branches page — locations inside the active company.', 'title' => 'Branches page — complete guide', 'steps' => [
            'A branch is a location INSIDE the active company — stock, sales, staff and documents can all be pinned to one. The page only ever shows branches of the company you are standing in; there is no cross-tenant list.',
            'What you see depends on your access: company-level users get every branch (active and inactive); a branch-restricted user sees only their assigned ACTIVE branches — the same slice every picker gives them.',
            'Columns: Name (with a Head Office badge), Code, Email, Phone, City, and an Active/Inactive badge. Search covers name, code, email, phone and city; the status filter and the export buttons (CSV/JSON/PDF/print, export.view-gated, every export audited) are in the table toolbar.',
            'Fields: name is required; code is optional but must be unique within the company; email/phone/address/city/state/postal_code/country describe the location; description is free text.',
            'Head Office is a singleton: at most one branch carries the flag — setting it on a branch atomically clears it on every sibling. It is a label, not extra power.',
            'Active/Inactive is lifecycle: an inactive branch keeps all its history but drops out of every picker — the sidebar switcher, document forms, stock views. It is the safe way to retire a location.',
            'Creating a branch is company-level configuration (branches.create): a restricted user cannot create one — it would land outside their own slice.',
            'Editing (branches.edit): restricted users may edit descriptive fields on their own branches only; changing is_head_office or is_active always requires company-level access because both ripple company-wide.',
            'Deleting (branches.delete, company-level only) is honest about consequences: records are NOT destroyed — employees, departments, customers, suppliers, sales, purchase orders, payslips and stock rows relocate to company level (branch_id NULL), which is exactly why branch-restricted users lose sight of them. Only stock transfers touching the branch and user branch grants are permanently removed. The dialog makes you type the branch name verbatim.',
            'You cannot delete the branch you are currently pinned to — the button is disabled on the page and the assistant refuses too; switch first.',
            'Branch pinning lives in the sidebar picker, not this page: any user may switch among the branches they can access — restricted users pick inside their slice, company-level users anywhere, and "All branches" clears the pin. Pinning narrows every scoped view; company-level (branch_id NULL) records stay visible to unrestricted users.',
            'In filter dropdowns, "Head Office" (branch_id 0) means company-level records — NULL branch_id rows. Restricted users never see that option.',
            'What is NOT here: assigning users to branches is the Users page; creating the tenant itself is Companies; moving stock between branches is Stock Transfers.',
            'Assistant tools: branches_list / get_branch (scoped reads mirroring the table), switch_branch / clear_branch (your working-location pin), create_branch / update_branch / delete_branch (preview → explicit confirmation → one-time token, routed through the real controller rules).',
        ], 'action' => $actor->hasPermission(['branches.manage', 'branches.view', 'branches.create', 'branches.edit']) ? ['type' => 'navigate', 'key' => 'branches', 'label' => 'Branches'] : null], fn ($v) => $v !== null);
    }

    private static function branchFingerprint($actor, array $payload, ?Branch $branch = null): string
    {
        $fresh = $actor->fresh();
        return hash('sha256', json_encode([$payload, session('current_company_id'), session('current_branch_id'),
            $fresh->only(['role', 'status', 'is_superadmin']),
            $fresh->accessibleBranchIds((int) session('current_company_id')),
            $branch?->only(['id', 'name', 'is_active', 'is_head_office', 'updated_at'])]));
    }

    private function branchMutationPending($actor, string $tool, array $details, string $scope): array
    {
        $token = self::issueConfirmToken($tool, $scope, $actor);
        Cache::put('assist-branch-pending:'.$actor->id.':'.(int) session('current_company_id'), [
            'tool' => $tool, 'branch_id' => $details['branch_id'] ?? null, 'confirm_token' => $token], now()->addMinutes(10));
        return $details + ['confirm_token' => $token, 'expires_minutes' => 10];
    }

    public static function pendingBranchConfirmation($actor): ?array
    {
        $pending = Cache::get('assist-branch-pending:'.$actor->id.':'.(int) session('current_company_id'));
        if (! is_array($pending)) return null;
        $token = Cache::get('assist-confirm:'.$pending['confirm_token']);
        if (! is_array($token) || (int) $token['user_id'] !== (int) $actor->id
            || (int) $token['company_id'] !== (int) session('current_company_id') || $token['tool'] !== $pending['tool']) return null;
        return Arr::only($pending, ['tool', 'branch_id', 'confirm_token']);
    }
}
