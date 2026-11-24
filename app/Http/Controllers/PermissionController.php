<?php

namespace App\Http\Controllers;

use App\Models\Permission;
use App\Models\Role;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PermissionController extends Controller
{
    /** Roles that define the platform privilege hierarchy. */
    private const SYSTEM_ROLES = ['admin', 'employee'];

    /**
     * F5 — segregation-of-duties pairs a single role must never hold.
     * Runtime creator≠approver checks exist on expenses/adjustments/
     * payslips, but this stops the collusion topology entirely: two users
     * on one role can't cross-approve each other's documents either.
     * The superadmin may override (small-team realities).
     */
    private const SOD_CONFLICTS = [
        ['sales.payment', 'sales.return'],                 // collect + refund the same sale
        ['expense.create', 'expense.approve'],             // submit + approve
        ['expense.approve', 'expense.pay'],                // approve + disburse
        ['expense.create', 'expense.pay'],                 // submit + disburse
        ['purchases.order.create', 'purchases.order.payment'],  // order + pay supplier
        ['purchases.order.create', 'purchases.receive.create'], // order + "receive" phantom stock
        ['stock_adjustment.create', 'stock_adjustment.post'],   // adjust + post
        ['payslip.create', 'payslip.approve'],             // generate + approve payroll
        ['payslip.approve', 'payslip.pay'],                // approve + disburse payroll
        ['journals.create', 'journals.approve'],           // draft + post journals
        ['users.create', 'permissions.assign'],            // mint users + shape powers
        ['users.edit', 'permissions.assign'],
        ['roles.manage', 'permissions.assign'],            // mint roles + grant powers
    ];

    public function index(): JsonResponse
    {
        // F18 — non-superadmin viewers never see platform-reserved codes:
        // they can't be granted to tenant roles anyway (grants are inert),
        // so hiding them removes a misleading escalation vector from the UI.
        // The holder count follows visibleTo: foreign-tenant role usage
        // stays invisible instead of leaking topology as a bare number.
        $actor = Auth::user();
        $visibleCompanyIds = $actor?->isSuperadmin()
            ? null
            : ($actor->accessibleCompanies()->pluck('id')->all() ?? []);

        $permissions = Permission::withCount(['roles' => function ($q) use ($visibleCompanyIds) {
            if ($visibleCompanyIds !== null) {
                $q->where(fn ($w) => $w->whereNull('company_id')
                    ->orWhereIn('company_id', $visibleCompanyIds));
            }
        }])->orderBy('name')->get();

        if (! Auth::user()?->isSuperadmin()) {
            $permissions = $permissions->reject(
                fn ($p) => \App\Models\User::isPlatformReserved($p->code)
            )->values();
        }

        return response()->json(['data' => $permissions]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:100', 'unique:permissions,code'],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        // API-created permissions are custom — deletable/editable later.
        // Seeded permissions carry is_system=true (migration default).
        $permission = Permission::create([...$validated, 'is_system' => false]);

        $this->logAudit('created', $permission, null, $permission->getAttributes());

        return response()->json([
            'message' => __('Permission created successfully'),
            'data' => $permission,
        ], 201);
    }

    public function show(Permission $permission): JsonResponse
    {
        $this->logAudit('viewed', $permission);

        // The holding-role list obeys the same visibility rule as the
        // role catalog — a tenant viewer must not learn foreign
        // companies' role names through here.
        $permission->setRelation('roles', Role::visibleTo(Auth::user())
            ->whereHas('permissions', fn ($q) => $q->whereKey($permission->id))
            ->orderBy('name')
            ->get());

        return response()->json(['data' => $permission]);
    }

    public function update(Request $request, Permission $permission): JsonResponse
    {
        // F3 — a permission's CODE is immutable infrastructure: renaming
        // one would silently transfer every existing grant to a different
        // capability (grant hijack). Only presentation fields may change.
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        $oldValues = $permission->getAttributes();

        $permission->update($validated);

        $this->logAudit('updated', $permission, $oldValues, $permission->fresh()->getAttributes());

        return response()->json([
            'message' => __('Permission updated successfully'),
            'data' => $permission,
        ]);
    }

    public function destroy(Permission $permission): JsonResponse
    {
        // F3 — seeded permissions are referenced by ROUTE_MAP/module
        // middleware; deleting one both revokes grants and can permanently
        // orphan the check (no row left to re-grant). In-use customs can't
        // be deleted either — detach first.
        if ($permission->is_system) {
            return $this->deny($permission, 'system permissions cannot be deleted — deactivate instead');
        }

        if ($permission->roles()->exists()) {
            return $this->deny($permission, 'permission is still granted to roles — remove the grants first');
        }

        $oldValues = $permission->getAttributes();
        $permName = $permission->name;

        $permission->delete();

        $this->logAudit('deleted', null, $oldValues, null, $permName);

        return response()->json([
            'message' => __('Permission deleted successfully'),
        ]);
    }

    /**
     * The SoD pair list assign() enforces — read-only metadata so the
     * Assign tab can mark conflicts on the checkboxes before a save
     * ever hits the 403.
     */
    public function sodConflicts(): JsonResponse
    {
        return response()->json(['data' => self::SOD_CONFLICTS]);
    }

    public function assign(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'role_id' => ['required', 'exists:roles,id'],
            'permission_ids' => ['required', 'array', 'max:500'],
            'permission_ids.*' => ['exists:permissions,id'],
        ]);

        $actor = Auth::user();
        $role = Role::with('permissions')->findOrFail($validated['role_id']);

        // System roles define the privilege hierarchy — only the platform
        // superadmin may rewrite them (a tenant admin could otherwise grant
        // 'admin' arbitrary perms, or strip it as a denial-of-service).
        if (in_array($role->code, self::SYSTEM_ROLES, true) && ! $actor->isSuperadmin()) {
            return $this->deny($role, 'system roles can only be modified by the platform owner');
        }

        // F2 — tenant actors may only sync permissions on roles their own
        // company owns; platform roles are superadmin-managed.
        if (! $role->isWritableBy($actor)) {
            return $this->deny($role, $role->company_id === null
                ? 'platform roles can only be modified by the platform owner'
                : 'cannot modify a role owned by another company');
        }

        // F18 — platform-reserved codes are superadmin-only grants; a tenant
        // admin must never attach backup/tenant-provisioning powers to a
        // role their company can hold (the grant would be inert anyway).
        if (! $actor->isSuperadmin()) {
            $platformCodes = Permission::whereIn('id', $validated['permission_ids'])
                ->pluck('code')
                ->filter(fn ($code) => \App\Models\User::isPlatformReserved($code));

            if ($platformCodes->isNotEmpty()) {
                return $this->deny($role, 'platform-reserved permissions cannot be granted to roles: '
                    . $platformCodes->implode(', '));
            }
        }

        // U2 — the same subset rule UserController enforces on user
        // assignment: nobody may attach a permission they don't hold
        // themselves (hasPermission honours {ns}.manage expansion).
        if (! $actor->isAdmin() && ! $actor->isSuperadmin()) {
            $grantedCodes = Permission::whereIn('id', $validated['permission_ids'])->pluck('code');
            $missing = $grantedCodes->reject(fn ($code) => $actor->hasPermission($code));

            if ($missing->isNotEmpty()) {
                return $this->deny($role, 'cannot grant permissions you do not hold: ' . $missing->implode(', '));
            }
        }

        // F5 — refuse role definitions that let one seat create AND
        // approve AND pay. Superadmin may override deliberately.
        $newCodes = Permission::whereIn('id', $validated['permission_ids'])->pluck('code')->all();
        if (! $actor->isSuperadmin()) {
            $conflicts = collect(self::SOD_CONFLICTS)->filter(
                fn ($pair) => in_array($pair[0], $newCodes, true) && in_array($pair[1], $newCodes, true)
            );
            if ($conflicts->isNotEmpty()) {
                return $this->deny($role, 'segregation-of-duties conflict: '
                    . $conflicts->map(fn ($p) => "{$p[0]} + {$p[1]}")->implode('; '));
            }
        }

        $oldPermissionIds = $role->permissions->pluck('id')->all();
        $oldPermissionCodes = $role->permissions->pluck('code')->all();

        // Sync and audit atomically — a crash between them must not leave
        // the grant applied without a trail.
        DB::transaction(function () use ($role, $validated, $oldPermissionIds, $oldPermissionCodes, $newCodes) {
            $role->permissions()->sync($validated['permission_ids']);

            AuditLog::create([
                'company_id' => session('current_company_id'),
                'user_id' => Auth::id(),
                'module' => 'permission',
                'action' => 'updated',
                'subject_type' => 'Role',
                'subject_id' => $role->id,
                'subject_name' => $role->name,
                'description' => "Assigned permissions to role \"{$role->name}\"",
                'old_values' => ['permission_ids' => $oldPermissionIds, 'permission_codes' => $oldPermissionCodes],
                'new_values' => [
                    'permission_ids' => $validated['permission_ids'],
                    'permission_codes' => $newCodes,
                    'added' => array_values(array_diff($newCodes, $oldPermissionCodes)),
                    'removed' => array_values(array_diff($oldPermissionCodes, $newCodes)),
                ],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
        });

        $role->load('permissions');

        // F18 — the response echoes the grant catalog back; veil
        // platform-reserved codes for non-superadmins exactly like
        // RoleController does (a tenant sync can only ever have
        // submitted non-reserved ids, so this only trims inert
        // superadmin-attached rows from what they see).
        if (! $actor->isSuperadmin()) {
            $role->setRelation('permissions', $role->permissions
                ->reject(fn ($p) => \App\Models\User::isPlatformReserved($p->code))
                ->values());
        }

        return response()->json([
            'message' => __('Permissions assigned successfully'),
            'data' => $role,
        ]);
    }

    /**
     * Audit a blocked authorization attempt, then 403.
     */
    private function deny(Role|Permission $subject, string $reason): JsonResponse
    {
        AuditLog::create([
            'company_id' => session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'permission',
            'action' => 'denied',
            'subject_type' => class_basename($subject),
            'subject_id' => $subject->id,
            'subject_name' => $subject->name,
            'description' => 'Blocked permission action: ' . $reason,
            'old_values' => null,
            'new_values' => null,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return response()->json(['message' => __('Forbidden: ') . $reason . '.'], 403);
    }

    private function logAudit(string $action, ?Permission $permission, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        AuditLog::create([
            'company_id' => session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'permission',
            'action' => $action,
            'subject_type' => 'Permission',
            'subject_id' => $permission?->id,
            'subject_name' => $subjectName ?? ($permission?->name ?? null),
            'description' => $this->buildDescription($action, $permission?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $permName): string
    {
        $name = $permName ?? 'Unknown permission';

        return match ($action) {
            'created' => "Created permission \"{$name}\"",
            'updated' => "Updated permission \"{$name}\"",
            'deleted' => "Deleted permission \"{$name}\"",
            'viewed' => "Viewed permission \"{$name}\"",
            default => "{$action} permission \"{$name}\"",
        };
    }
}
