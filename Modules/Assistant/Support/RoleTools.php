<?php

namespace Modules\Assistant\Support;

use App\Http\Controllers\PermissionController;
use App\Http\Controllers\RoleController;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

trait RoleTools
{
    private const ROLE_FIELDS = [
        'name' => ['type' => 'string'], 'code' => ['type' => 'string', 'description' => 'Lowercase global identifier, e.g. branch_manager. Immutable while assigned.'],
        'description' => ['type' => ['string', 'null']], 'status' => ['type' => 'string', 'enum' => ['active', 'inactive']],
    ];

    private const ROLE_TOOLS = [
        'roles_search' => [
            'description' => 'Paginated Roles-page catalog: every role YOUR tenant can see (platform/shared roles plus this company\'s own; foreign tenants\' roles do not exist here). Shows owner, system flag, writability and grant count. Search name/code/description.',
            'parameters' => ['search' => ['type' => 'string'], 'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer']],
            'permission' => 'roles.view', 'handler' => 't_roles_search',
        ],
        'get_role' => [
            'description' => 'One visible role by role_id: name, code, description, status, owner, system flag, whether you may edit it, and its full permission grant catalog (platform-reserved codes are hidden from tenant viewers, matching the page). Explain "what does the X role allow".',
            'parameters' => ['role_id' => ['type' => 'integer', 'required' => true]],
            'permission' => 'roles.view', 'handler' => 't_get_role',
        ],
        'role_permission_catalog' => [
            'description' => 'The Permission List tab: every permission you may see, grouped by module — name, code, description, status, system flag and how many of YOUR visible roles hold it. Requires permissions.list (an exact-match grant; .manage never implies it). Search name/code/description, filter module namespace or status. Includes the segregation-of-duties pair list when you also hold permissions.assign.',
            'parameters' => ['search' => ['type' => 'string'], 'module' => ['type' => 'string', 'description' => 'Filter by namespace prefix, e.g. sales, users, expense.'],
                'status' => ['type' => 'string', 'enum' => ['all', 'active', 'inactive']], 'page' => ['type' => 'integer']],
            'permission' => 'permissions.list', 'handler' => 't_role_permission_catalog',
        ],
        'get_permission' => [
            'description' => 'One permission by permission_id or code: name, code, description, status, system flag, whether you may grant it, its segregation-of-duties partners (if any), and WHICH of your visible roles hold it. Foreign-tenant role usage is never disclosed. Requires permissions.list.',
            'parameters' => ['permission_id' => ['type' => 'integer'], 'code' => ['type' => 'string']],
            'permission' => 'permissions.list', 'handler' => 't_get_permission',
        ],
        'create_role' => [
            'description' => 'Create a role definition for THIS company (tenant actors cannot mint platform roles; only the platform owner chooses another owner). Code must be globally unique; name unique within the owning scope. Grant permissions afterwards via assign_role_permissions. Preview + explicit confirmation + confirm_token.',
            'parameters' => [...self::ROLE_FIELDS, 'name' => ['type' => 'string', 'required' => true], 'code' => ['type' => 'string', 'required' => true], 'company_id' => ['type' => ['integer', 'null'], 'description' => 'Superadmin only: owning company id or null for a platform role. Ignored for tenant actors.'], 'confirm_token' => ['type' => 'string']],
            'permission' => 'roles.create', 'handler' => 't_create_role',
        ],
        'update_role' => [
            'description' => 'Edit a writable role\'s name/code/description/status. Code rename is refused while any user holds the role or a pending grant. Deactivating revokes the role\'s grants from ALL holders immediately. Omitted fields stay unchanged. Preview + explicit confirmation + confirm_token.',
            'parameters' => ['role_id' => ['type' => 'integer', 'required' => true], 'changes' => ['type' => 'object', 'properties' => self::ROLE_FIELDS, 'additionalProperties' => false, 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'roles.edit', 'handler' => 't_update_role',
        ],
        'delete_role' => [
            'description' => 'Delete one writable role definition. Refused for system roles and any role still assigned (role or pending_role) — reassign those users first. Requires confirm_name matching the exact role name. Preview + explicit confirmation + confirm_token.',
            'parameters' => ['role_id' => ['type' => 'integer', 'required' => true], 'confirm_name' => ['type' => 'string', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'roles.delete', 'handler' => 't_delete_role',
        ],
        'assign_role_permissions' => [
            'description' => 'Sync a writable role\'s permission grants. Give explicit deltas: add_permission_ids / remove_permission_ids, or permission_ids for the complete desired set. The backend refuses grants you do not hold, platform-reserved codes (tenant actors), and segregation-of-duties pairs (superadmin may override). Changes hit EVERY holder of the role immediately and are audited. Preview shows added/removed codes; requires explicit confirmation + confirm_token.',
            'parameters' => ['role_id' => ['type' => 'integer', 'required' => true],
                'permission_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Complete desired set; mutually exclusive with the deltas.'],
                'add_permission_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'remove_permission_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'confirm_token' => ['type' => 'string']],
            'permission' => 'permissions.assign', 'handler' => 't_assign_role_permissions',
        ],
        'create_permission_definition' => [
            'description' => 'Platform owner only (permissions.manage is platform-reserved): define a new permission code in the global catalog. Code is permanent and immutable — choose carefully. Preview + confirm_token.',
            'parameters' => ['name' => ['type' => 'string', 'required' => true], 'code' => ['type' => 'string', 'required' => true], 'description' => ['type' => ['string', 'null']], 'status' => ['type' => 'string', 'enum' => ['active', 'inactive']], 'confirm_token' => ['type' => 'string']],
            'permission' => 'permissions.manage', 'handler' => 't_create_permission',
        ],
        'update_permission_definition' => [
            'description' => 'Platform owner only: rename a permission\'s display name/description or deactivate it. The CODE can never change — grants would silently transfer (grant hijack). Deactivating removes the grant from every holder. Preview + confirm_token.',
            'parameters' => ['permission_id' => ['type' => 'integer', 'required' => true], 'changes' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'description' => ['type' => ['string', 'null']], 'status' => ['type' => 'string', 'enum' => ['active', 'inactive']]], 'additionalProperties' => false, 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'permissions.manage', 'handler' => 't_update_permission',
        ],
        'delete_permission_definition' => [
            'description' => 'Platform owner only: delete a CUSTOM permission that no role holds. System (seeded) permissions can only be deactivated, never deleted. Requires confirm_code matching the exact code. Preview + confirm_token.',
            'parameters' => ['permission_id' => ['type' => 'integer', 'required' => true], 'confirm_code' => ['type' => 'string', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'permissions.manage', 'handler' => 't_delete_permission',
        ],
        'get_roles_guide' => [
            'description' => 'Complete Roles page guide: role ownership (platform vs company), system roles, code immutability, writability, the permission catalog, the Assign tab, segregation-of-duties, and how roles differ from user-level grants and branch scope.',
            'parameters' => [], 'permission' => null, 'handler' => 't_get_roles_guide',
        ],
        'get_permissions_guide' => [
            'description' => 'Complete Permissions page guide: the Permission List and Assign tabs, who sees each, catalog grouping/search/status, system badge, roles-in-use count, code immutability, delete rules, the full-sync assign flow, segregation-of-duties, and the platform-owner-only definition tools.',
            'parameters' => [], 'permission' => null, 'handler' => 't_get_permissions_guide',
        ],
    ];

    private function roleVisible(int $id, $actor): ?Role
    {
        return Role::with(['permissions', 'company:id,name'])->visibleTo($actor)->find($id);
    }

    private function veilRole(Role $role, $actor): Role
    {
        if (! $actor->isSuperadmin()) {
            $role->setRelation('permissions', $role->permissions
                ->reject(fn ($p) => User::isPlatformReserved($p->code))->values());
        }
        return $role;
    }

    private function roleMap(Role $role, $actor, bool $withGrants = false): array
    {
        $base = $role->only(['id', 'name', 'code', 'description', 'status', 'company_id']) + [
            'owner' => $role->company?->name ?? 'Platform',
            'is_system' => in_array($role->code, ['admin', 'employee'], true),
            'writable_by_you' => $role->isWritableBy($actor),
            'holders' => User::where('role', $role->code)->orWhere('pending_role', $role->code)->count(),
        ];
        if ($withGrants) {
            $base['permissions'] = $role->permissions->map->only(['id', 'code', 'name', 'description', 'status'])->all();
        }
        return $base;
    }

    private function t_roles_search(array $a, $actor): array
    {
        $v = Validator::make($a, ['search' => 'sometimes|string|max:200', 'page' => 'sometimes|integer|min:1|max:100000', 'per_page' => 'sometimes|integer|min:1|max:50'])->validate();
        $q = Role::with('company:id,name')->visibleTo($actor)->orderBy('name')->orderBy('id');
        if (! empty($v['search'])) {
            $term = '%'.trim($v['search']).'%';
            $q->where(fn ($w) => $w->where('name', 'like', $term)->orWhere('code', 'like', $term)->orWhere('description', 'like', $term));
        }
        $p = $q->paginate($v['per_page'] ?? 20, ['*'], 'page', $v['page'] ?? 1);
        return ['summary' => $p->total().' role(s) visible to you (platform/shared + this company\'s own).',
            'data' => ['total' => $p->total(), 'current_page' => $p->currentPage(), 'last_page' => $p->lastPage()],
            'table' => ['columns' => ['id', 'name', 'code', 'owner', 'status', 'system', 'writable_by_you'],
                'rows' => $p->getCollection()->map(fn ($r) => $this->roleMap($r, $actor))->all()]];
    }

    private function t_get_role(array $a, $actor): array
    {
        $id = filter_var($a['role_id'] ?? null, FILTER_VALIDATE_INT);
        $role = $id ? $this->roleVisible($id, $actor) : null;
        if (! $role) return ['error' => 'Role not found — it does not exist or belongs to another company.'];
        return ['summary' => 'Role details and grant catalog; platform-reserved grants are hidden from tenant viewers.', 'data' => $this->roleMap($this->veilRole($role, $actor), $actor, true)];
    }

    private function t_role_permission_catalog(array $a, $actor): array
    {
        $v = Validator::make($a, ['search' => 'sometimes|string|max:200', 'module' => 'sometimes|string|max:60',
            'status' => 'sometimes|in:all,active,inactive', 'page' => 'sometimes|integer|min:1|max:100000'])->validate();
        $visibleCompanyIds = $actor->accessibleCompanies()->pluck('id')->all();
        $q = Permission::withCount(['roles' => function ($rq) use ($actor, $visibleCompanyIds) {
            if (! $actor->isSuperadmin()) {
                $rq->where(fn ($w) => $w->whereNull('company_id')->orWhereIn('company_id', $visibleCompanyIds));
            }
        }])->orderBy('code');
        $rows = $q->get()->reject(fn ($p) => ! $actor->isSuperadmin() && User::isPlatformReserved($p->code));
        if (! empty($v['search'])) {
            $term = mb_strtolower(trim($v['search']));
            $rows = $rows->filter(fn ($p) => str_contains(mb_strtolower($p->code.' '.$p->name.' '.$p->description), $term));
        }
        if (! empty($v['module'])) {
            $mod = mb_strtolower(trim($v['module']));
            $rows = $rows->filter(fn ($p) => str_starts_with($p->code, $mod.'.'));
        }
        if (! empty($v['status']) && $v['status'] !== 'all') {
            $rows = $rows->filter(fn ($p) => $p->status === $v['status']);
        }
        $rows = $rows->values();
        $page = (int) ($v['page'] ?? 1);
        $slice = $rows->slice(($page - 1) * 100, 100);
        $data = ['total' => $rows->count(), 'page' => $page, 'last_page' => max(1, (int) ceil($rows->count() / 100)),
            'modules' => $rows->map(fn ($p) => explode('.', $p->code)[0])->unique()->sort()->values()->all()];
        if ($actor->hasPermission('permissions.assign')) {
            $data['sod_conflicts'] = app(PermissionController::class)->sodConflicts()->getData(true)['data'];
        }
        return ['summary' => $rows->count().' permission(s) in your visible catalog (platform-reserved codes are never listed for tenant accounts).',
            'data' => $data,
            'table' => ['columns' => ['id', 'code', 'name', 'description', 'status', 'is_system', 'roles_count'],
                'rows' => $slice->map->only(['id', 'code', 'name', 'description', 'status', 'is_system', 'roles_count'])->values()->all()]];
    }

    private function t_get_permission(array $a, $actor): array
    {
        $v = Validator::make($a, ['permission_id' => 'sometimes|integer|min:1', 'code' => 'sometimes|string|max:100'])->validate();
        $permission = ! empty($v['permission_id'])
            ? Permission::find($v['permission_id'])
            : (! empty($v['code']) ? Permission::where('code', $v['code'])->first() : null);
        if (! $permission) return ['error' => 'Permission not found — resolve its id or exact code from the catalog first.'];
        if (! $actor->isSuperadmin() && User::isPlatformReserved($permission->code)) {
            return ['error' => 'That permission is platform-reserved and not part of your visible catalog.'];
        }
        $holders = Role::visibleTo($actor)->whereHas('permissions', fn ($q) => $q->whereKey($permission->id))
            ->orderBy('name')->get()->map(fn ($r) => $r->only(['id', 'name', 'code', 'status']) + [
                'owner' => $r->company?->name ?? 'Platform', 'is_system' => in_array($r->code, ['admin', 'employee'], true),
            ])->all();
        $data = $permission->only(['id', 'name', 'code', 'description', 'status', 'is_system']) + [
            'grantable_by_you' => $actor->isSuperadmin() || ! User::isPlatformReserved($permission->code),
            'exact_grant_required' => in_array($permission->code, (array) config('security.exact_match_permissions'), true),
            'holder_roles' => $holders, 'holder_roles_visible_count' => count($holders),
        ];
        if ($actor->hasPermission('permissions.assign')) {
            $pairs = app(PermissionController::class)->sodConflicts()->getData(true)['data'];
            $data['sod_partners'] = collect($pairs)->filter(fn ($p) => in_array($permission->code, $p, true))
                ->map(fn ($p) => $p[0] === $permission->code ? $p[1] : $p[0])->values()->all();
        }
        return ['summary' => 'Permission detail; holder_roles lists only roles YOUR tenant can see, never foreign-tenant usage.', 'data' => $data];
    }

    private static function roleFingerprint($actor, array $payload, ?Role $role = null): string
    {
        $fresh = $actor->fresh();
        return hash('sha256', json_encode([$payload, session('current_company_id'), session('current_branch_id'),
            $fresh->only(['role', 'status', 'is_superadmin']), $fresh->permissionCodes(),
            $fresh->accessibleCompanies()->pluck('id')->all(), $fresh->accessibleBranchIds((int) session('current_company_id')),
            $role?->only(['id', 'name', 'code', 'description', 'status', 'company_id', 'updated_at']),
            $role?->permissions->sortBy('id')->pluck('id')->all()]));
    }

    private function roleMutationPending($actor, string $tool, array $details, string $scope): array
    {
        $token = self::issueConfirmToken($tool, $scope, $actor);
        Cache::put('assist-role-pending:'.$actor->id.':'.(int) session('current_company_id'), [
            'tool' => $tool, 'role_id' => $details['role_id'] ?? null, 'branch_id' => session('current_branch_id'), 'confirm_token' => $token], now()->addMinutes(10));
        return $details + ['confirm_token' => $token, 'expires_minutes' => 10];
    }

    public static function pendingRoleConfirmation($actor): ?array
    {
        $pending = Cache::get('assist-role-pending:'.$actor->id.':'.(int) session('current_company_id'));
        if (! is_array($pending) || (int) $pending['branch_id'] !== (int) session('current_branch_id')) return null;
        $token = Cache::get('assist-confirm:'.$pending['confirm_token']);
        if (! is_array($token) || (int) $token['user_id'] !== (int) $actor->id
            || (int) $token['company_id'] !== (int) session('current_company_id') || $token['tool'] !== $pending['tool']) return null;
        return Arr::only($pending, ['tool', 'role_id', 'confirm_token']);
    }

    private function callRoleController(callable $call): array
    {
        try {
            $response = $call();
            $body = $response->getData(true);
            return [$response->getStatusCode() < 400 ? 'summary' : 'error' => $body['message'] ?? 'Role operation failed.', 'data' => Arr::except($body, ['data'])];
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ['error' => 'Validation failed: '.implode(' ', array_map(fn ($m) => implode(' ', $m), $e->errors()))];
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return ['error' => $e->getMessage() ?: 'Forbidden.'];
        }
    }

    private function roleRequest(string $method, string $uri, array $payload): Request
    {
        $request = Request::create($uri, $method, $payload);
        $request->setLaravelSession(request()->hasSession() ? request()->session() : app('session')->driver());
        return $request;
    }

    private function rolePayload(array $fields): array
    {
        if ($unknown = array_diff(array_keys($fields), ['name', 'code', 'description', 'status', 'company_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['fields' => 'Unsupported role fields: '.implode(', ', $unknown)]);
        }
        return Validator::make($fields, [
            'name' => 'sometimes|string|max:255', 'code' => 'sometimes|string|max:100',
            'description' => 'sometimes|nullable|string|max:2000', 'status' => 'sometimes|in:active,inactive',
            'company_id' => 'sometimes|nullable|exists:companies,id',
        ])->validate();
    }

    private function t_create_role(array $a, $actor): array
    {
        $payload = $this->rolePayload(Arr::only($a, ['name', 'code', 'description', 'status', 'company_id'])) + ['status' => 'active'];
        if (! $actor->isSuperadmin()) unset($payload['company_id']);
        if (! $actor->isSuperadmin() && ! session('current_company_id')) return ['error' => 'Select an authorized company first.'];
        if (! $actor->isSuperadmin() && $actor->accessibleBranchIds((int) session('current_company_id')) !== null) {
            return ['error' => 'Role definitions are company-level configuration — a branch-restricted account cannot create them.'];
        }
        $scope = self::roleFingerprint($actor, ['create', $payload]);
        if (! self::confirmTokenValid($a, 'create_role', $scope, $actor)) {
            return ['summary' => 'Review the new role, then ask for explicit confirmation. The role is owned by your active company and starts with no permission grants — assign them afterwards. Codes must be globally unique.',
                'data' => $this->roleMutationPending($actor, 'create_role', ['name' => $payload['name'], 'code' => $payload['code'], 'status' => $payload['status']], $scope)];
        }
        $result = $this->callRoleController(fn () => app(RoleController::class)->store($this->roleRequest('POST', '/api/roles', $payload)));
        if (isset($result['summary'])) $result['data']['action_hint'] = 'Use assign_role_permissions to grant permissions to this role.';
        return $result;
    }

    private function t_update_role(array $a, $actor): array
    {
        $id = filter_var($a['role_id'] ?? null, FILTER_VALIDATE_INT);
        $role = $id ? $this->roleVisible($id, $actor) : null;
        if (! $role) return ['error' => 'Role not found — it does not exist or belongs to another company.'];
        if (in_array($role->code, ['admin', 'employee'], true) && ! $actor->isSuperadmin()) return ['error' => 'System roles can only be modified by the platform owner.'];
        if (! $role->isWritableBy($actor)) return ['error' => 'You cannot modify this role — it is a platform role or owned by a company you lack company-level access to.'];
        $changes = $a['changes'] ?? [];
        if (! is_array($changes) || ! $changes) return ['error' => 'changes must be an object of supported fields (name, code, description, status).'];
        $changes = $this->rolePayload($changes);
        unset($changes['company_id']); // re-owning stays a human superadmin step
        $payload = $role->only(['name', 'code', 'description', 'status']);
        $payload = array_replace($payload, $changes);
        $scope = self::roleFingerprint($actor, ['update', $payload], $role);
        if (! self::confirmTokenValid($a, 'update_role', $scope, $actor)) {
            $warnings = [];
            if (($changes['status'] ?? null) === 'inactive' && $role->status === 'active') $warnings[] = 'Deactivating revokes this role\'s grants from ALL holders immediately.';
            if (isset($changes['code']) && $changes['code'] !== $role->code) $warnings[] = 'Code renames are refused while the role is assigned to users or pending grants.';
            return ['summary' => 'Review the exact role changes, then ask for explicit confirmation. '.implode(' ', $warnings),
                'data' => $this->roleMutationPending($actor, 'update_role', ['role_id' => $role->id, 'name' => $role->name, 'changes' => $changes], $scope)];
        }
        return $this->callRoleController(fn () => app(RoleController::class)->update($this->roleRequest('PUT', '/api/roles/'.$role->id, $payload), $role));
    }

    private function t_delete_role(array $a, $actor): array
    {
        $id = filter_var($a['role_id'] ?? null, FILTER_VALIDATE_INT);
        $role = $id ? $this->roleVisible($id, $actor) : null;
        if (! $role) return ['error' => 'Role not found — it does not exist or belongs to another company.'];
        if (in_array($role->code, ['admin', 'employee'], true)) return ['error' => 'System roles can never be deleted.'];
        if (! $role->isWritableBy($actor)) return ['error' => 'You cannot modify this role — it is a platform role or owned by a company you lack company-level access to.'];
        if (($a['confirm_name'] ?? '') !== $role->name) return ['error' => 'confirm_name must match the exact role name: '.$role->name];
        if (User::where('role', $role->code)->orWhere('pending_role', $role->code)->exists()) {
            return ['error' => 'This role is still assigned to users or pending grants — reassign them first.'];
        }
        $scope = self::roleFingerprint($actor, ['delete'], $role);
        if (! self::confirmTokenValid($a, 'delete_role', $scope, $actor)) {
            return ['summary' => 'Permanently delete role "'.$role->name.'" ('.$role->code.')? Its permission grants are removed with it. This cannot be undone; ask for explicit confirmation.',
                'data' => $this->roleMutationPending($actor, 'delete_role', ['role_id' => $role->id, 'name' => $role->name, 'code' => $role->code], $scope)];
        }
        return $this->callRoleController(fn () => app(RoleController::class)->destroy($role));
    }

    private function t_assign_role_permissions(array $a, $actor): array
    {
        $id = filter_var($a['role_id'] ?? null, FILTER_VALIDATE_INT);
        $role = $id ? Role::with('permissions')->visibleTo($actor)->find($id) : null;
        if (! $role) return ['error' => 'Role not found — it does not exist or belongs to another company.'];
        if (in_array($role->code, ['admin', 'employee'], true) && ! $actor->isSuperadmin()) {
            return ['error' => 'System role grants can only be modified by the platform owner.'];
        }
        if (! $role->isWritableBy($actor)) return ['error' => 'You cannot modify this role\'s grants — it is a platform role or owned by a company outside your company-level access.'];
        $v = Validator::make($a, [
            'permission_ids' => 'sometimes|array|max:500', 'permission_ids.*' => 'integer|exists:permissions,id',
            'add_permission_ids' => 'sometimes|array|max:500', 'add_permission_ids.*' => 'integer|exists:permissions,id',
            'remove_permission_ids' => 'sometimes|array|max:500', 'remove_permission_ids.*' => 'integer|exists:permissions,id',
        ])->validate();
        if (isset($v['permission_ids']) && (isset($v['add_permission_ids']) || isset($v['remove_permission_ids']))) {
            return ['error' => 'Use either permission_ids (full set) or the add/remove deltas — not both.'];
        }
        $current = $role->permissions->pluck('id')->map('intval')->all();
        $target = isset($v['permission_ids'])
            ? array_values(array_unique(array_map('intval', $v['permission_ids'])))
            : array_values(array_diff(array_unique([...$current, ...array_map('intval', $v['add_permission_ids'] ?? [])]), array_map('intval', $v['remove_permission_ids'] ?? [])));
        sort($target); sort($current);
        if ($target === $current) return ['summary' => 'No change — the role already holds exactly that grant set.'];
        // Pre-flight the same refusals the controller enforces, so the
        // preview explains WHY before a token is even minted.
        $codes = Permission::whereIn('id', $target)->pluck('code');
        if (! $actor->isSuperadmin()) {
            $reserved = $codes->filter(fn ($c) => User::isPlatformReserved($c));
            if ($reserved->isNotEmpty()) return ['error' => 'Platform-reserved permissions cannot be granted: '.$reserved->implode(', ')];
            if (! $actor->isAdmin()) {
                $missing = $codes->reject(fn ($c) => $actor->hasPermission($c));
                if ($missing->isNotEmpty()) return ['error' => 'You cannot grant permissions you do not hold: '.$missing->implode(', ')];
            }
            $pairs = app(PermissionController::class)->sodConflicts()->getData(true)['data'];
            $hit = collect($pairs)->filter(fn ($p) => in_array($p[0], $codes->all(), true) && in_array($p[1], $codes->all(), true));
            if ($hit->isNotEmpty()) {
                return ['error' => 'Segregation-of-duties conflict — one role may not hold: '.$hit->map(fn ($p) => "{$p[0]} + {$p[1]}")->implode('; ')];
            }
        }
        $added = array_values(array_diff($target, $current));
        $removed = array_values(array_diff($current, $target));
        $scope = self::roleFingerprint($actor, ['assign', $role->id, $target], $role);
        if (! self::confirmTokenValid($a, 'assign_role_permissions', $scope, $actor)) {
            return ['summary' => 'Review the grant diff for "'.$role->name.'", then ask for explicit confirmation. This changes what EVERY holder of the role can do immediately and is audited.',
                'data' => $this->roleMutationPending($actor, 'assign_role_permissions', [
                    'role_id' => $role->id, 'role' => $role->name,
                    'adding' => Permission::whereIn('id', $added)->pluck('code')->sort()->values()->all(),
                    'removing' => Permission::whereIn('id', $removed)->pluck('code')->sort()->values()->all(),
                    'final_count' => count($target)], $scope)];
        }
        return $this->callRoleController(fn () => app(PermissionController::class)->assign(
            $this->roleRequest('POST', '/api/permissions/assign', ['role_id' => $role->id, 'permission_ids' => $target])));
    }

    private function t_create_permission(array $a, $actor): array
    {
        $payload = Validator::make($a, ['name' => 'required|string|max:255', 'code' => 'required|string|max:100|unique:permissions,code',
            'description' => 'sometimes|nullable|string|max:2000', 'status' => 'sometimes|in:active,inactive'])->validate() + ['status' => 'active'];
        $scope = self::roleFingerprint($actor, ['create_permission', $payload]);
        if (! self::confirmTokenValid($a, 'create_permission_definition', $scope, $actor)) {
            return ['summary' => 'Review the new permission definition — its code is permanent and can never be renamed. Confirm to create it.',
                'data' => $this->roleMutationPending($actor, 'create_permission_definition', ['name' => $payload['name'], 'code' => $payload['code'], 'status' => $payload['status']], $scope)];
        }
        return $this->callRoleController(fn () => app(PermissionController::class)->store($this->roleRequest('POST', '/api/permissions', $payload)));
    }

    private function t_update_permission(array $a, $actor): array
    {
        $id = filter_var($a['permission_id'] ?? null, FILTER_VALIDATE_INT);
        $permission = $id ? Permission::find($id) : null;
        if (! $permission) return ['error' => 'Permission not found.'];
        $changes = $a['changes'] ?? [];
        if (! is_array($changes) || ! $changes) return ['error' => 'changes must include name, description or status.'];
        $changes = Validator::make($changes, ['name' => 'sometimes|string|max:255', 'description' => 'sometimes|nullable|string|max:2000', 'status' => 'sometimes|in:active,inactive'])->validate();
        $payload = $permission->only(['name', 'description', 'status']);
        $payload = array_replace($payload, $changes);
        $scope = self::roleFingerprint($actor, ['update_permission', $permission->id, $payload]);
        if (! self::confirmTokenValid($a, 'update_permission_definition', $scope, $actor)) {
            $warn = ($changes['status'] ?? null) === 'inactive' && $permission->status === 'active' ? ' Deactivating removes this grant from every role and holder immediately.' : '';
            return ['summary' => 'Review the permission changes.'.$warn.' The code is immutable by design; confirm to apply.',
                'data' => $this->roleMutationPending($actor, 'update_permission_definition', ['permission_id' => $permission->id, 'code' => $permission->code, 'changes' => $changes], $scope)];
        }
        return $this->callRoleController(fn () => app(PermissionController::class)->update($this->roleRequest('PUT', '/api/permissions/'.$permission->id, $payload), $permission));
    }

    private function t_delete_permission(array $a, $actor): array
    {
        $id = filter_var($a['permission_id'] ?? null, FILTER_VALIDATE_INT);
        $permission = $id ? Permission::withCount('roles')->find($id) : null;
        if (! $permission) return ['error' => 'Permission not found.'];
        if ($permission->is_system) return ['error' => 'System permissions cannot be deleted — deactivate them instead.'];
        if ($permission->roles_count > 0) return ['error' => 'This permission is still granted to roles — remove the grants first.'];
        if (($a['confirm_code'] ?? '') !== $permission->code) return ['error' => 'confirm_code must match the exact permission code: '.$permission->code];
        $scope = self::roleFingerprint($actor, ['delete_permission', $permission->id]);
        if (! self::confirmTokenValid($a, 'delete_permission_definition', $scope, $actor)) {
            return ['summary' => 'Permanently delete custom permission "'.$permission->code.'"? This cannot be undone; confirm explicitly.',
                'data' => $this->roleMutationPending($actor, 'delete_permission_definition', ['permission_id' => $permission->id, 'code' => $permission->code], $scope)];
        }
        return $this->callRoleController(fn () => app(PermissionController::class)->destroy($permission));
    }

    private function t_get_roles_guide(array $a, $actor): array
    {
        return array_filter(['summary' => 'Roles & permission assignment — definitions, ownership, system roles and grant rules.', 'title' => 'Roles page — complete guide', 'steps' => [
            'The Roles page lists every role visible to you: platform roles (shared, owned by the platform) plus roles owned by YOUR accessible companies. Roles owned by other tenants are invisible — not hidden rows, they simply do not exist in this catalog. Columns: Name, Code, Owner (System/Platform/company badge), Description, Status and Actions.',
            'Each user holds exactly ONE role via users.role which stores the role CODE — the same code across every company the user belongs to. Privileges come only from the role\'s permission grants; there are no per-user permission overrides anywhere in this system.',
            'System roles admin and employee are protected: only the platform owner may edit or delete them, and their codes are immutable even for the owner — isAdmin() and the employee portal gate resolve by those codes. Tenant users see them as System-badge rows; to the Roles page the admin role\'s power is its bypass tier, not necessarily a long grant list.',
            'Ownership: tenant-created roles are owned by the active company (set automatically — the form has no owner field for tenant users). Only the platform owner can create platform (shared) roles or re-own a role to another company. Role names must be unique within their owning scope; codes must be globally unique.',
            'Writable vs readable: you can read any visible role, but editing/deleting requires it to be owned by a company where YOU hold company-level (unrestricted) access — a branch-restricted manager sees Read-only. Creating a role also requires company-level access.',
            'Create/edit fields: name, code, description and status — nothing else. A code cannot be renamed while any user holds the role or a pending grant (users resolve roles by code). Deactivating a role instantly revokes its grants from every holder until reactivated; the Users page keeps showing the code, but it grants nothing.',
            'Delete asks for confirmation and is refused for system roles and any role still in use (assigned or pending). Reassign those users first — deleting would orphan their access into a permissionless login.',
            'Permission grants are edited on the Permissions → Assign tab (or assign_role_permissions), not on the role form. It is a full sync of the role\'s grant set: the catalog is grouped by module with checkboxes; the saved set REPLACES the current grants and is audited with the added/removed codes.',
            'Grant limits the backend enforces: you cannot attach a permission you do not hold yourself (admin/superadmin exempt); tenant actors cannot grant platform-reserved codes (backups, tenant provisioning, permission-definition CRUD, currency management); segregation-of-duties pairs — like expense.create+expense.approve, payslip.approve+payslip.pay, users.edit+permissions.assign — are refused for everyone except the platform owner, who may override deliberately.',
            'Permission definitions themselves (the global catalog: name, code, description, status) are platform-owned infrastructure. Their codes are immutable, system (seeded) permissions can only be deactivated, and only unused custom permissions can be deleted — all by the platform owner (permissions.manage is platform-reserved). Deactivating a permission removes that grant from every holder.',
            'How it differs from nearby pages: Roles define reusable privilege SETS; the Users page assigns one role plus company/branch access per account (role expiry and maker-checker pending grants live there, not here). Permission alone is never full authorization — account status, lockout, role expiry, module availability, subscription and resource scope still apply. An admin-bypass role holder skips tenant permission checks entirely; only platform-reserved codes still bind them.',
            'Assistant tools: roles_search / get_role / role_permission_catalog (reads); create_role / update_role / delete_role / assign_role_permissions (writes, confirm_token each); permission-definition CRUD exists only for the platform owner. The model resolves role IDs via user_assignment_options or roles_search — never invent a role ID or a permission code that is not in the catalog.',
        ], 'action' => $actor->hasPermission('roles.view') ? ['type' => 'navigate', 'key' => 'roles', 'label' => 'Roles'] : null], fn ($v) => $v !== null);
    }

    private function t_get_permissions_guide(array $a, $actor): array
    {
        return array_filter(['summary' => 'Permissions page — the catalog tab and the Assign tab, in full.', 'title' => 'Permissions page — complete guide', 'steps' => [
            'The Permissions page has TWO tabs. "Permission List" needs permissions.list — an exact-match code a .manage grant never implies. "Assign Permissions" needs ALL of: permissions.assign, permissions.list, and roles.view (or roles.manage). Holding only some of them hides the tab server-side too — the page is honest, not just the UI.',
            'Permission List tab: the whole catalog grouped into collapsible module sections (the part before the dot in each code). Search matches name, code and description; the All/Active/Inactive filter shows live counts; Expand all / Collapse all controls the groups. There is no paging — the catalog is one live list.',
            'Each row shows the name, a purple System badge for seeded codes, the status badge, a roles count (how many of YOUR visible roles hold it — foreign-tenant usage never leaks even as a number), the monospace code and the description.',
            'Rows are capability definitions, not grants: editing a permission changes name/description/status only — its CODE is immutable by design, because renaming would silently transfer every existing grant to a different capability (grant hijack).',
            'Deleting is allowed only for CUSTOM permissions with zero holding roles — system permissions show no delete button and in-use customs show "in use" instead. Deactivating a permission removes its grant from every holder at once; that is the real "remove it everywhere" path. Both delete and create/update of definitions sit behind permissions.manage — a platform-reserved code only the superadmin can effectively hold.',
            'Assign tab: pick a role from the dropdown — read-only roles are labeled with their owner (system/platform/company name) and get an amber read-only banner; you can view their grants but only an owner with company-level access can change them.',
            'The checkbox catalog is grouped by module with Select All / Deselect All globally and per module, and a live "X of N selected" counter. The saved set is a FULL SYNC — it replaces the role\'s entire grant list, not just the boxes you ticked, and the audit row records the added and removed codes.',
            'Segregation of duties: conflicting pairs (e.g. expense.create + expense.approve, payslip.approve + payslip.pay, users.edit + permissions.assign, roles.manage + permissions.assign) are marked with a warning listing every active pair and which checkboxes conflict. For non-superadmin accounts the Save button is BLOCKED while any pair is selected — the backend refuses it too. The platform owner may override deliberately.',
            'The admin role is special: its grants are symbolic — holders bypass permission checks entirely, so SoD warnings on that role get a quiet note instead of a block, and changing its grants does not change what admins can actually do. Only the platform owner may edit system roles anyway.',
            'Backend rules the page and assistant both enforce: you cannot grant a permission you do not hold yourself (admin/superadmin exempt); tenant actors cannot attach platform-reserved codes (they are hidden from the catalog and refused on submit); inactive permissions grant nothing; changes apply to EVERY holder of the role immediately and are audited.',
            'What is NOT here: there is no per-user permission assignment (a user\'s powers come from their single role), no permission import/export, no bulk delete, and no way to see which users hold a code — that question goes through get_user_privileges or the Users page instead.',
            'Assistant tools: role_permission_catalog (the list tab), get_permission (one code + the visible roles holding it + its SoD partners), assign_role_permissions (the assign sync — preview, diff, explicit confirmation, one-time token), and platform-owner-only definition writes. Grant changes are never applied from chat text alone — a backend-issued confirm_token is required.',
        ], 'action' => $actor->hasPermission('permissions.list') ? ['type' => 'navigate', 'key' => 'permissions', 'label' => 'Permissions'] : null], fn ($v) => $v !== null);
    }
}
