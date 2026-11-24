<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    /**
     * Roles that define the platform privilege hierarchy ('admin' bypasses
     * every permission check; 'employee' is the permissionless portal
     * role). Rewriting or deleting them is a superadmin-only operation —
     * a tenant admin must never reshape the roles they themselves hold.
     */
    private const SYSTEM_ROLES = ['admin', 'employee'];

    public function index(): JsonResponse
    {
        // F2 — actors see platform roles plus their own tenant's roles,
        // never another company's custom roles.
        $actor = Auth::user();
        $roles = Role::with(['permissions', 'company:id,name'])
            ->visibleTo($actor)
            ->orderBy('name')
            ->get();

        $this->veilReservedPermissions($roles);
        $this->flagWritableAndSystem($roles, $actor);

        return response()->json(['data' => $roles]);
    }

    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->get('search', ''));
        $limit = min((int) $request->get('limit', 30), 100);

        $query = Role::select(['id', 'name', 'code', 'description'])
            ->visibleTo(Auth::user());

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $roles = $query->orderBy('name')->limit($limit)->get();

        return response()->json(['data' => $roles]);
    }

    public function store(Request $request): JsonResponse
    {
        // F2 — tenant actors' roles are owned by their session company;
        // only the superadmin mints platform-wide (NULL-company) roles or
        // picks a specific tenant. Resolve the owner BEFORE validation so
        // a client-supplied company_id can't dodge the name check.
        $actor = Auth::user();
        $ownerCompanyId = $actor->isSuperadmin()
            ? $request->input('company_id')
            : session('current_company_id');

        if (! $actor->isSuperadmin() && ! $ownerCompanyId) {
            return response()->json(['message' => __('No company context — cannot create a role.')], 422);
        }

        // Minting a role definition is company-level config — the catalog
        // can power (or expose) users across every branch, not just the
        // creator's slice. Restricted actors keep read visibility (visibleTo)
        // but can't author tenant-wide grants.
        if (! $actor->isSuperadmin()) {
            \App\Support\BranchScope::assertCanViewCompanyLevel();
        }

        $validated = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('roles', 'name')->where(
                    fn ($q) => $ownerCompanyId ? $q->where('company_id', $ownerCompanyId) : $q->whereNull('company_id')
                ),
            ],
            'code' => ['required', 'string', 'max:100', 'unique:roles,code'],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'company_id' => ['nullable', 'exists:companies,id'],
        ]);

        $validated['company_id'] = $ownerCompanyId ?: null;

        $role = Role::create($validated);

        $this->logAudit('created', $role, null, $role->getAttributes());

        return response()->json([
            'message' => __('Role created successfully'),
            'data' => $role,
        ], 201);
    }

    public function show(Role $role): JsonResponse
    {
        // F2 — even reads are tenant-scoped: a foreign company's role card
        // reveals nothing (visibleTo hides it → 404, not 403-with-metadata).
        $visible = Role::visibleTo(Auth::user())->whereKey($role->id)->exists();
        if (! $visible) {
            return response()->json(['message' => __('Not found.')], 404);
        }

        $this->logAudit('viewed', $role);

        $role->load('permissions');
        $this->veilReservedPermissions([$role]);

        return response()->json(['data' => $role]);
    }

    /**
     * Lightweight label resolution for async selects — no audit, no
     * permission topology (unlike show(), which loads the grant catalog).
     */
    public function lookup(Role $role): JsonResponse
    {
        $visible = Role::visibleTo(Auth::user())->whereKey($role->id)->exists();
        if (! $visible) {
            return response()->json(['message' => __('Not found.')], 404);
        }

        return response()->json(['data' => $role->only(['id', 'name', 'code'])]);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        if ($deny = $this->assertNotSystemRole($role, 'edit')) {
            return $deny;
        }

        if ($deny = $this->assertRoleWritable($role)) {
            return $deny;
        }

        // Only the superadmin may re-own a role to another company (or
        // promote it to a platform role); tenant actors can't move scope.
        // Resolve the TARGET owner before validation — the name check
        // must run against the scope the role is moving INTO, or a
        // re-own could mint a duplicate name in the destination company.
        $actor = Auth::user();
        $targetCompanyId = $actor->isSuperadmin()
            ? $request->input('company_id', $role->company_id)
            : $role->company_id;

        $validated = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('roles', 'name')->ignore($role->id)
                    ->where(fn ($q) => $targetCompanyId ? $q->where('company_id', $targetCompanyId) : $q->whereNull('company_id')),
            ],
            'code' => ['required', 'string', 'max:100', Rule::unique('roles', 'code')->ignore($role->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'company_id' => ['nullable', 'exists:companies,id'],
        ]);

        if (! $actor->isSuperadmin()) {
            unset($validated['company_id']);
        }

        // F11 — renaming a role's code silently strips it from every
        // holder (users.role stores the code), so it's refused while the
        // role is assigned. Rename first, assign later is not a thing.
        // pending_role holders count too — a queued grant resolves
        // through the same code column.
        if ($validated['code'] !== $role->code
            && \App\Models\User::where('role', $role->code)->orWhere('pending_role', $role->code)->exists()) {
            return $this->deny($role, 'cannot rename the code of a role that is still assigned to users');
        }

        $oldValues = $role->getAttributes();

        $role->update($validated);

        $this->logAudit('updated', $role, $oldValues, $role->fresh()->getAttributes());

        return response()->json([
            'message' => __('Role updated successfully'),
            'data' => $role,
        ]);
    }

    public function destroy(Role $role): JsonResponse
    {
        if ($deny = $this->assertNotSystemRole($role, 'delete')) {
            return $deny;
        }

        if ($deny = $this->assertRoleWritable($role)) {
            return $deny;
        }

        // A role in use can't just vanish — users.role stores the code
        // (F11 dropped the legacy numeric-id fallback), and orphaned users
        // hit the permissionless-login gate. pending_role counts as "in
        // use" too — deleting would orphan queued grants into
        // "the pending role no longer exists" on approve.
        $inUse = \App\Models\User::where('role', $role->code)
            ->orWhere('pending_role', $role->code)
            ->exists();

        if ($inUse) {
            return $this->deny($role, 'cannot delete a role that is still assigned to users');
        }

        $oldValues = $role->getAttributes();
        $roleName = $role->name;

        $role->delete();

        $this->logAudit('deleted', null, $oldValues, null, $roleName);

        return response()->json([
            'message' => __('Role deleted successfully'),
        ]);
    }

    /**
     * System roles are superadmin-only; attempted edits by anyone else are
     * audited as denied actions.
     */
    private function assertNotSystemRole(Role $role, string $verb): ?JsonResponse
    {
        if (! in_array($role->code, self::SYSTEM_ROLES, true)) {
            return null;
        }

        if (Auth::user()?->isSuperadmin()) {
            // Even the platform owner may not rename a system role's code —
            // isAdmin()/the login gate resolve by 'admin' and 'employee'.
            if ($verb === 'edit' && request()->input('code') !== $role->code) {
                return $this->deny($role, "system role code \"{$role->code}\" is immutable");
            }

            return null;
        }

        return $this->deny($role, "cannot {$verb} system role \"{$role->code}\" — platform owner only");
    }

    /**
     * F2 — non-superadmins may only mutate roles owned by their own
     * tenant. Platform roles (company_id NULL) are superadmin-only.
     */
    private function assertRoleWritable(Role $role): ?JsonResponse
    {
        if ($role->isWritableBy(Auth::user())) {
            return null;
        }

        return $this->deny($role, $role->company_id === null
            ? 'platform roles can only be modified by the platform owner'
            : 'cannot modify a role owned by another company');
    }

    /**
     * Decorate rows for the management UI: `is_writable` mirrors
     * isWritableBy (single accessible-company fetch, not per-row), and
     * `is_system` marks the hierarchy codes the edit/delete guards
     * reserve for the platform owner.
     */
    private function flagWritableAndSystem(iterable $roles, \App\Models\User $actor): void
    {
        foreach ($roles as $role) {
            // Mirrors isWritableBy: unrestricted membership in the owning
            // tenant, not mere branch-derived reach.
            $role->is_writable = $actor->isSuperadmin()
                || ($role->company_id !== null && $actor->hasCompanyAccess($role->company_id));
            $role->is_system = in_array($role->code, self::SYSTEM_ROLES, true);
        }
    }

    /**
     * F18 — `api/permissions` hides platform-reserved codes from
     * non-superadmins; apply the same veil wherever a role's grant
     * catalog is serialized, so a platform role's row can't leak them
     * through the nested relation.
     */
    private function veilReservedPermissions(iterable $roles): void
    {
        if (Auth::user()?->isSuperadmin()) {
            return;
        }

        foreach ($roles as $role) {
            $role->setRelation('permissions', $role->permissions
                ->reject(fn ($p) => \App\Models\User::isPlatformReserved($p->code))
                ->values());
        }
    }

    /**
     * Audit a blocked authorization attempt, then 403.
     */
    private function deny(Role $role, string $reason): JsonResponse
    {
        AuditLog::create([
            'company_id' => session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'role',
            'action' => 'denied',
            'subject_type' => 'Role',
            'subject_id' => $role->id,
            'subject_name' => $role->name,
            'description' => 'Blocked role action: ' . $reason,
            'old_values' => null,
            'new_values' => null,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return response()->json(['message' => __('Forbidden: ') . $reason . '.'], 403);
    }

    private function logAudit(string $action, ?Role $role, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        AuditLog::create([
            'company_id' => session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'role',
            'action' => $action,
            'subject_type' => 'Role',
            'subject_id' => $role?->id,
            'subject_name' => $subjectName ?? ($role?->name ?? null),
            'description' => $this->buildDescription($action, $role?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $roleName): string
    {
        $name = $roleName ?? 'Unknown role';

        return match ($action) {
            'created' => "Created role \"{$name}\"",
            'updated' => "Updated role \"{$name}\"",
            'deleted' => "Deleted role \"{$name}\"",
            'viewed' => "Viewed role \"{$name}\"",
            default => "{$action} role \"{$name}\"",
        };
    }
}
