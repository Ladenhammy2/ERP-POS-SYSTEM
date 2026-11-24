<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Models\User;
use App\Models\Branch;
use App\Models\Role;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use App\Support\TableParams;

class UserController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $isTableRequest = $request->filled('page') || $request->filled('per_page')
            || $request->filled('sort') || $request->filled('export');

        if ($isTableRequest) {
            $query = $this->indexQuery($request);

            $this->applySort($query, $request, [
                'name' => 'users.name',
                'email' => 'users.email',
                'role' => 'users.role',
                'status' => 'users.status',
                'department' => fn($q, $dir) => $q
                    ->leftJoin('departments', 'departments.id', '=', 'users.department_id')
                    ->orderBy('departments.name', $dir),
            ], 'users.name', 'asc');

            if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'users', 'Users')) {
                return $response;
            }

            $perPage = TableParams::perPage($request, 25);

            return response()->json($query->paginate($perPage));
        }

        $payload = Cache::remember('lookup:users:' . sha1(json_encode([
            'company_id' => Session::get('current_company_id'),
            'user_id' => (int) Auth::id(),
        ])), now()->addSeconds(60), function () {
            return ['data' => $this->indexQuery(request())->orderBy('users.name')->get()];
        });

        return response()->json($payload);
    }

    public function managementQuery()
    {
        $actor = Auth::user();
        $companyId = (int) Session::get('current_company_id');
        $query = User::query();
        if (! $actor || ! $companyId || ! $actor->accessibleCompanies()->contains('id', $companyId)) return $query->whereRaw('1 = 0');
        $query->where(fn ($q) => $q->whereHas('companies', fn ($c) => $c->where('companies.id', $companyId))
            ->orWhereHas('branches', fn ($b) => $b->where('branches.company_id', $companyId)));
        $ids = $actor->accessibleBranchIds($companyId);
        $pin = Session::get('current_branch_id');
        if ($pin) \App\Support\BranchScope::assertCanAccess((int) $pin);
        if ($ids !== null || $pin) {
            $query->where(function ($q) use ($ids, $pin, $companyId) {
                $q->whereHas('branches', fn ($b) => $b->whereIn('branches.id', $pin ? [(int) $pin] : $ids));
                if ($ids === null) {
                    $q->orWhere(fn ($w) => $w->whereHas('companies', fn ($c) => $c->where('companies.id', $companyId))
                        ->whereDoesntHave('branches', fn ($b) => $b->where('branches.company_id', $companyId)));
                }
            });
        }
        return $query;
    }

    private function indexQuery(Request $request)
    {
        $companyId = Session::get('current_company_id');
        $query = User::with($this->scopedUserLoads())->select('users.*')
            ->whereIn('users.id', $this->managementQuery()->select('users.id'));

        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->whereHas('companies', function ($cq) use ($companyId) {
                    $cq->where('companies.id', $companyId);
                })->orWhereHas('branches', function ($bq) use ($companyId) {
                    $bq->whereHas('company', function ($cq) use ($companyId) {
                        $cq->where('companies.id', $companyId);
                    });
                });
            });
        } else {
            $query->whereRaw('1 = 0');
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('users.name', 'like', "%{$search}%")
                    ->orWhere('users.email', 'like', "%{$search}%")
                    ->orWhere('users.phone', 'like', "%{$search}%")
                    ->orWhere('users.role', 'like', "%{$search}%")
                    ->orWhereHas('department', function ($dq) use ($search) {
                        $dq->where('departments.name', 'like', "%{$search}%");
                    });
            });
        }

        return $query;
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'accessor' => fn($row) => $row->name],
            ['name' => 'email', 'label' => __('Email'), 'accessor' => fn($row) => $row->email],
            ['name' => 'phone', 'label' => __('Phone'), 'accessor' => fn($row) => $row->phone],
            ['name' => 'department', 'label' => __('Department'), 'accessor' => fn($row) => $row->department?->name],
            ['name' => 'role', 'label' => __('Role'), 'accessor' => fn($row) => $row->role],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn($row) => $row->status],
        ];
    }

    /**
     * Lightweight search endpoint for user autocomplete (e.g. sales person dropdown).
     */
    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        $query = User::query()->orderBy('name');

        $companyId = Session::get('current_company_id');
        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->whereHas('companies', function ($cq) use ($companyId) {
                    $cq->where('companies.id', $companyId);
                })->orWhereHas('branches', function ($bq) use ($companyId) {
                    $bq->whereHas('company', function ($cq) use ($companyId) {
                        $cq->where('companies.id', $companyId);
                    });
                });
            });
        } else {
            $query->whereRaw('1 = 0');
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        // F10 — the picker feeds sales/expense/HR dropdowns company-wide, so
        // it stays authenticated + tenant-scoped; but email (the PII part of
        // enumeration) only ships to user-management viewers, and a session
        // with zero effective permissions (e.g. the self-service employee
        // portal) gets no directory at all.
        $actor = Auth::user();
        if ($actor && ! $actor->isAdmin() && ! $actor->isSuperadmin() && $actor->permissionCodes() === []) {
            return response()->json(['message' => __('You do not have permission to perform this action.')], 403);
        }

        // Employee forms ask for only-unlinked users (plus the user already
        // linked to the employee being edited, mirroring the
        // unlinked_only/current_user_id convention on api/employees/search).
        if ($request->boolean('unlinked_only')) {
            $currentEmployeeId = $request->integer('current_employee_id');
            $query->whereNotExists(fn ($s) => $s->selectRaw('1')
                ->from('employees')
                ->whereColumn('employees.user_id', 'users.id')
                ->when($currentEmployeeId, fn ($q) => $q->where('employees.id', '!=', $currentEmployeeId)));
        }

        $withEmail = $actor?->hasPermission(['users.view', 'users.manage']) ?? false;
        $users = $query->limit($limit)->get(['id', 'name', 'email'])
            ->map(fn ($u) => $withEmail ? $u : $u->only(['id', 'name']));

        return response()->json(['data' => $users]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', \Illuminate\Validation\Rules\Password::default()],
            'phone' => ['nullable', 'string', 'max:50'],
            'role' => ['required', 'exists:roles,id'],
            'role_expires_at' => ['nullable', 'date'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'department_id' => ['nullable', \App\Support\TenantRule::existsForBranch('departments')],
            'company_ids' => ['nullable', 'array', 'max:500'],
            'company_ids.*' => ['exists:companies,id'],
            'branch_ids' => ['nullable', 'array', 'max:500'],
            'branch_ids.*' => ['exists:branches,id'],
            'employee_id' => ['nullable', \App\Support\TenantRule::existsForBranch('employees')],
        ]);

        if ($deny = $this->assertRoleAssignable((int) $validated['role'])) {
            return $deny;
        }

        // F13 — maker-checker: an elevated role requested by a non-superadmin
        // lands in pending_* and takes effect only after a different
        // authorized user approves it. The new account can't log in until
        // then (the sentinel code resolves to no role → no permissions).
        $newRole = Role::findOrFail((int) $validated['role']);
        $needsApproval = $this->roleNeedsApproval($newRole) && ! Auth::user()->isSuperadmin();
        $roleExpiresAt = $validated['role_expires_at'] ?? null;
        unset($validated['role_expires_at']);

        $validated['role'] = $needsApproval ? '__pending__' : $newRole->code;

        $companyIds = $request->input('company_ids', []);
        $branchIds = $request->input('branch_ids', []);

        // Only fall back to the session company when NOTHING was assigned —
        // a user created with explicit branch picks must stay branch-only;
        // auto-attaching the company would silently grant them every branch.
        // A branch-restricted actor can't grant company membership either:
        // they hand out a copy of their own slice instead.
        if (empty($companyIds) && empty($branchIds)) {
            $companyId = Session::get('current_company_id');
            $actor = Auth::user();
            if ($companyId && ($actor->isSuperadmin() || $actor->hasCompanyAccess($companyId))) {
                $companyIds = [$companyId];
            } elseif ($companyId) {
                $branchIds = $actor->accessibleBranchIds($companyId) ?? [];
            }
        }

        if ($deny = $this->assertIdsAssignable($companyIds, $branchIds)) {
            return $deny;
        }

        // F14 — user row, access pivots, employee link and audit are one
        // atomic unit; a crash mid-way must not leave a half-granted account.
        $user = DB::transaction(function () use ($validated, $companyIds, $branchIds, $request, $newRole, $needsApproval, $roleExpiresAt) {
            $user = User::create($validated);

            if ($needsApproval) {
                $user->pending_role = $newRole->code;
                $user->pending_role_expires_at = $roleExpiresAt;
                $user->role_change_requested_by = Auth::id();
                $user->role_change_requested_at = now();
                $user->save();
            } else {
                $user->role_expires_at = $roleExpiresAt;
                $user->role_granted_by = Auth::id();
                $user->save();
            }

            if (!empty($companyIds)) {
                $user->companies()->attach($companyIds);
            }

            if (!empty($branchIds)) {
                $user->branches()->attach($branchIds);
            }

            // Link employee record if provided
            if ($request->filled('employee_id')) {
                Employee::where('id', $request->input('employee_id'))->update(['user_id' => $user->id]);
            }

            if ($needsApproval) {
                $this->logAudit('role_change_requested', $user, null, [
                    'pending_role' => $newRole->code,
                    'pending_role_expires_at' => $roleExpiresAt,
                ]);
            } else {
                $this->logAudit('created', $user, null, $user->fresh()->getAttributes());
            }

            return $user;
        });

        return response()->json([
            'message' => $needsApproval
                ? 'User created — role assignment is pending approval by another manager'
                : 'User created successfully',
            'data' => $user->load($this->scopedUserLoads()),
            'role_pending_approval' => $needsApproval,
        ], 201);
    }

    /**
     * Lightweight label resolution for async selects. Unlike show(), this is
     * not an audit-worthy "view user" action. Same protections as
     * api/users/search: permissionless sessions get nothing and email only
     * ships to user-management viewers.
     */
    public function lookup(User $user): JsonResponse
    {
        $actor = Auth::user();
        if ($actor && ! $actor->isAdmin() && ! $actor->isSuperadmin() && $actor->permissionCodes() === []) {
            return response()->json(['message' => __('You do not have permission to perform this action.')], 403);
        }

        if ($deny = $this->assertUserInScope($user)) {
            return $deny;
        }

        $withEmail = $actor?->hasPermission(['users.view', 'users.manage']) ?? false;

        return response()->json(['data' => $user->only($withEmail ? ['id', 'name', 'email'] : ['id', 'name'])]);
    }

    public function show(User $user): JsonResponse
    {
        if ($deny = $this->assertUserInScope($user)) {
            return $deny;
        }

        $this->logAudit('viewed', $user);

        return response()->json(['data' => $user->load($this->scopedUserLoads())]);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        // The seeded bootstrap account is protected from tenant actors —
        // only the platform superadmin may edit/deactivate it (an unkillable
        // account is a liability if it's ever compromised).
        if ($user->email === 'admin@pay.com' && ! Auth::user()?->isSuperadmin()) {
            return response()->json(['message' => __('The bootstrap admin can only be managed by the platform owner')], 403);
        }

        if ($deny = $this->assertUserInScope($user)) {
            return $deny;
        }

        if ($deny = $this->assertNotAdminTarget($user, 'edit')) {
            return $deny;
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', \Illuminate\Validation\Rules\Password::default()],
            'phone' => ['nullable', 'string', 'max:50'],
            // Blank = "leave the queued grant alone" — only valid while the
            // target is __pending__; a decided role can never be unset.
            'role' => [\Illuminate\Validation\Rule::requiredIf(fn () => $user->role !== '__pending__'), 'nullable', 'exists:roles,id'],
            'role_expires_at' => ['nullable', 'date'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'department_id' => ['nullable', \App\Support\TenantRule::existsForBranch('departments')],
            'company_ids' => ['nullable', 'array', 'max:500'],
            'company_ids.*' => ['exists:companies,id'],
            'branch_ids' => ['nullable', 'array', 'max:500'],
            'branch_ids.*' => ['exists:branches,id'],
            'employee_id' => ['nullable', \App\Support\TenantRule::existsForBranch('employees')],
        ]);

        if (empty($validated['password'])) {
            unset($validated['password']);
        }

        // A blank role on a __pending__ target preserves the queued grant —
        // unrelated edits (name, phone, status) no longer force a decision.
        // There is no submitted role to check assignability for.
        $roleProvided = $request->filled('role');
        if ($roleProvided && ($deny = $this->assertRoleAssignable((int) $validated['role'], $user))) {
            return $deny;
        }

        if ($deny = $this->assertIdsAssignable(
            $request->input('company_ids', []),
            $request->input('branch_ids', []),
            $user
        )) {
            return $deny;
        }

        // U9 — refuse the mutation if it would leave a company with no
        // active administrator (or the platform with no superadmin).
        if ($deny = $this->assertNotLastAdmin($user, $validated)) {
            return $deny;
        }

        // F13 — maker-checker on elevated grants. A role change to an
        // elevated role by a non-superadmin becomes a pending request that a
        // different authorized user must approve. Demotions away from
        // elevated roles always apply immediately.
        $newRole = null;
        $roleChanged = false;
        $expiryRequested = false;
        $roleExpiresAt = null;
        $queueForApproval = false;

        if ($roleProvided) {
            $newRole = Role::findOrFail((int) $validated['role']);
            $roleChanged = $newRole->code !== $user->role;
            $expiryRequested = array_key_exists('role_expires_at', $validated);
            $roleExpiresAt = $validated['role_expires_at'] ?? null;

            $queueForApproval = ! Auth::user()->isSuperadmin()
                && $roleChanged
                && $this->roleNeedsApproval($newRole);
        }
        unset($validated['role'], $validated['role_expires_at']);

        $oldValues = $user->getAttributes();
        $actor = Auth::user();
        $passwordResetByAdmin = isset($validated['password']);
        $wasDeactivated = ($oldValues['status'] ?? 'active') === 'active'
            && $validated['status'] === 'inactive';

        // F14 — profile update, role grant, pivots, session kills and the
        // audit row commit together; a partial grant never persists.
        DB::transaction(function () use (
            $user, $validated, $oldValues, $actor, $passwordResetByAdmin,
            $wasDeactivated, $request, $newRole, $queueForApproval,
            $roleChanged, $expiryRequested, $roleExpiresAt
        ) {
            if ($queueForApproval) {
                $user->pending_role = $newRole->code;
                $user->pending_role_expires_at = $roleExpiresAt;
                $user->role_change_requested_by = $actor->id;
                $user->role_change_requested_at = now();
            } elseif ($newRole) {
                // U11 — users.role stores the role CODE, not the numeric id.
                $validated['role'] = $newRole->code;

                if ($roleChanged) {
                    $user->role_granted_by = $actor->id;
                    $validated['role_expires_at'] = $roleExpiresAt;
                } elseif ($expiryRequested) {
                    $validated['role_expires_at'] = $roleExpiresAt;
                }

                // A decided grant clears any earlier pending request.
                if ($roleChanged) {
                    $user->pending_role = null;
                    $user->pending_role_expires_at = null;
                    $user->role_change_requested_by = null;
                    $user->role_change_requested_at = null;
                }
            }

            $user->update($validated);

            // U6 — a password set here is an administrative reset. It is
            // also the unlock path: a fresh credential must not inherit a
            // stale brute-force lockout (fields aren't fillable — set
            // directly).
            if ($passwordResetByAdmin) {
                $user->failed_login_count = 0;
                $user->locked_until = null;
                $user->lockout_count = 0;
            }
            $user->save();

            // Any sessions the target holds (possibly attacker-controlled)
            // die now.
            if ($passwordResetByAdmin) {
                \App\Support\SessionKiller::forUser(
                    $user->id,
                    $actor->id === $user->id ? $request->session()->getId() : null
                );
            }

            // U1/U5 — deactivation ends access immediately, not at session expiry.
            if ($wasDeactivated) {
                \App\Support\SessionKiller::forUser($user->id);
            }

            // Merge, don't clobber: pivots outside the actor's own access
            // are preserved — a scoped manager edits only the slice they
            // can see and can never revoke (or even notice) the rest.
            if ($request->has('company_ids')) {
                $user->companies()->sync(array_values(array_unique(array_merge(
                    array_map('intval', $request->input('company_ids', [])),
                    $this->preservedAccessIds($actor, $user, 'companies')
                ))));
            }

            if ($request->has('branch_ids')) {
                $user->branches()->sync(array_values(array_unique(array_merge(
                    array_map('intval', $request->input('branch_ids', [])),
                    $this->preservedAccessIds($actor, $user, 'branches')
                ))));
            }

            // Clear a stale department tag — a department belongs to one
            // company; once the user's membership there is revoked the tag
            // would silently mis-target activity audiences (SCOPE-005).
            if ($user->department_id) {
                $deptCompanyId = \App\Models\HRMbot\Department::withoutGlobalScopes()
                    ->whereKey($user->department_id)
                    ->value('company_id');
                if ($deptCompanyId && ! $user->accessibleCompanies()->contains('id', $deptCompanyId)) {
                    $user->forceFill(['department_id' => null])->saveQuietly();
                }
            }

            // Handle employee linking
            if ($request->has('employee_id')) {
                // Unlink any previous employee linked to this user — company-
                // pinned but NOT branch-scoped: an employee row at a foreign
                // branch is invisible under the global scope, so a scoped
                // unlink would silently leave it attached → the user ends up
                // dual-linked and self-service's `where(user_id)->first()`
                // binds whichever row the planner returns first.
                Employee::withoutGlobalScopes()
                    ->where('company_id', Session::get('current_company_id'))
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $request->input('employee_id'))
                    ->update(['user_id' => null]);
                // Link the new employee (or unlink if null)
                if ($request->filled('employee_id')) {
                    Employee::where('id', $request->input('employee_id'))->update(['user_id' => $user->id]);
                }
            }

            if ($queueForApproval) {
                $this->logAudit('role_change_requested', $user, null, [
                    'pending_role' => $newRole->code,
                    'pending_role_expires_at' => $roleExpiresAt,
                ]);
            } else {
                $this->logAudit('updated', $user, $oldValues, $user->fresh()->getAttributes());
            }
        });

        return response()->json([
            'message' => $queueForApproval
                ? 'User updated — role assignment is pending approval by another manager'
                : 'User updated successfully',
            'data' => $user->load($this->scopedUserLoads()),
            'role_pending_approval' => $queueForApproval,
        ]);
    }

    public function destroy(User $user): JsonResponse
    {
        if ($user->email === 'admin@pay.com' && ! Auth::user()?->isSuperadmin()) {
            return response()->json(['message' => __('The bootstrap admin can only be managed by the platform owner')], 403);
        }

        if ($deny = $this->assertUserInScope($user)) {
            return $deny;
        }

        if ($deny = $this->assertNotAdminTarget($user, 'delete')) {
            return $deny;
        }

        // U9 — deleting always removes the user's access entirely.
        if ($deny = $this->assertNotLastAdmin($user, null)) {
            return $deny;
        }

        $oldValues = $user->getAttributes();
        $userName = $user->name;

        // U5/U6 — kill live sessions before the soft delete; the row stays
        // (deleted_at) so audit rows and created_by links keep their owner.
        \App\Support\SessionKiller::forUser($user->id);

        // F14 — deletion and its audit row commit together.
        DB::transaction(function () use ($user, $oldValues, $userName) {
            $user->delete();
            $this->logAudit('deleted', null, $oldValues, null, $userName);
        });

        return response()->json([
            'message' => __('User deleted successfully'),
        ]);
    }

    /**
     * Pivot eager-loads are actor-scoped: the companies/branches relations
     * must not leak grant topology the viewer can't see. A target's OTHER
     * tenants (foreign `company_user`/`branch_user` rows) are hidden, and
     * for a restricted actor the in-company `branches` load is narrowed to
     * their accessible slice — matching the merge-preserve contract that a
     * manager "can never notice" grants outside their slice.
     */
    private function scopedUserLoads(): array
    {
        $companyId = Session::get('current_company_id');
        $accessible = $companyId
            ? (Auth::user()->accessibleBranchIds($companyId))
            : [];

        return [
            'department',
            'companies' => fn ($q) => $companyId
                ? $q->where('companies.id', $companyId)
                : $q->whereRaw('1 = 0'),
            'branches' => function ($q) use ($companyId, $accessible) {
                $q->where('branches.company_id', $companyId ?? -1);
                if ($accessible !== null) {
                    $q->whereIn('branches.id', $accessible);
                }
            },
            'roleModel',
        ];
    }

    /**
     * Company IDs the actor can operate in: their direct companies plus
     * the companies of any assigned branches.
     *
     * @return list<int>
     */
    private function accessibleCompanyIds(User $user): array
    {
        return $user->companies()->pluck('companies.id')
            ->merge($user->branches()->pluck('branches.company_id'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The target user must share at least one company with the actor —
     * prevents reading/mutating users of other tenants. Superadmins pass.
     */
    private function assertUserInScope(User $target): ?JsonResponse
    {
        $actor = Auth::user();

        if ($actor->isSuperadmin() || $actor->id === $target->id) {
            return null;
        }

        $targetCompanies = $target->companies()->pluck('companies.id')
            ->merge($target->branches()->pluck('branches.company_id'))
            ->unique();

        $shared = $targetCompanies->intersect($this->accessibleCompanyIds($actor));

        if ($shared->isEmpty()) {
            return $this->deny('out-of-scope user', $target);
        }

        // AC4 — a shared tenant isn't enough for a branch-restricted actor:
        // user management over an account must stay inside the actor's own
        // slice. For every shared company where the actor is restricted, the
        // target must hold at least one of the actor's accessible branches —
        // otherwise a branch manager could password-reset/deactivate staff
        // belonging only to foreign branches (or company-level members).
        $targetBranchIds = $target->branches()->pluck('branches.id')->map(fn ($id) => (int) $id);

        foreach ($shared as $companyId) {
            $allowed = $actor->accessibleBranchIds((int) $companyId);
            if ($allowed === null || $targetBranchIds->intersect($allowed)->isNotEmpty()) {
                return null; // unrestricted leg, or a shared branch
            }
        }

        return $this->deny('out-of-scope user', $target);
    }

    /**
     * Non-admin actors may not modify users holding the admin role —
     * blocks password resets/role changes on admins (account takeover).
     */
    private function assertNotAdminTarget(User $target, string $verb): ?JsonResponse
    {
        $actor = Auth::user();

        // Platform superadmins are only mutable by other superadmins —
        // a tenant admin sharing a company must never reset the owner's
        // password or demote them.
        if ($target->is_superadmin && !$actor->isSuperadmin()) {
            return $this->deny("cannot {$verb} a platform superadmin", $target);
        }

        if ($actor->isAdmin()) {
            return null;
        }

        if ($target->role === 'admin' || $target->resolvedRole()?->code === 'admin') {
            return $this->deny("cannot {$verb} a user with the admin role", $target);
        }

        return null;
    }

    /**
     * The actor may only assign a role whose permission set is a subset
     * of their own — a user-manager cannot mint admins or any role more
     * powerful than themselves.
     *
     * F1 — 'admin' is a hierarchy tier, not a permission set: its power is
     * the isAdmin() code bypass, so a subset diff of its permission rows
     * is meaningless (it may hold none at all). Only admins may grant it.
     * F2 — company-owned roles only resolve inside their own tenant.
     */
    private function assertRoleAssignable(int $roleId, ?User $target = null): ?JsonResponse
    {
        $actor = Auth::user();
        $role = Role::with('permissions')->find($roleId);

        if (! $role) {
            return $this->deny('unknown role', $target, $roleId);
        }

        if ($role->code === 'admin' && ! $actor->isAdmin() && ! $actor->isSuperadmin()) {
            return $this->deny('only an administrator may grant the admin role', $target, $roleId);
        }

        // Nobody rewrites their own role — self-promotion stops here.
        if ($target && $target->id === $actor->id && $target->role !== $role->code) {
            return $this->deny('you cannot change your own role', $target, $roleId);
        }

        if (! $actor->isSuperadmin() && $role->company_id !== null) {
            $companyIds = $actor->accessibleCompanies()->pluck('id');
            if (! $companyIds->contains($role->company_id)) {
                return $this->deny('cannot assign a role owned by another company', $target, $roleId);
            }
        }

        if ($actor->isAdmin() || $actor->isSuperadmin()) {
            return null;
        }

        // Same subset rule PermissionController::assign enforces —
        // hasPermission honours {ns}.manage expansion.
        $missing = $role->permissions->pluck('code')
            ->reject(fn ($code) => $actor->hasPermission($code));

        if ($missing->isNotEmpty()) {
            return $this->deny("cannot assign role \"{$role->name}\" — it grants permissions you do not have", $target, $roleId);
        }

        return null;
    }

    /**
     * Company/branch ids being attached must be inside the actor's own
     * access — no attaching users (or self) to foreign tenants.
     *
     * A company membership additionally requires unrestricted (company-
     * level) access to that company: reaching a tenant through a branch
     * assignment isn't enough, or a branch-scoped manager could mint
     * company-wide membership for anyone.
     *
     * On updates, ids the target already holds count as "kept", not new
     * grants — a scoped manager re-submitting the form carries forward
     * access they can't even see (the sync merge preserves it); only
     * genuinely new foreign ids are refused.
     */
    private function assertIdsAssignable(array $companyIds, array $branchIds, ?User $target = null): ?JsonResponse
    {
        $actor = Auth::user();

        if ($actor->isSuperadmin() || (empty($companyIds) && empty($branchIds))) {
            return null;
        }

        $accessible = $this->accessibleCompanyIds($actor);
        $manageable = $this->manageableCompanyIds($actor);
        $heldCompanies = $target ? $target->companies()->pluck('companies.id')->all() : [];
        $heldBranches = $target ? $target->branches()->pluck('branches.id')->all() : [];

        if (array_diff(array_map('intval', $companyIds), $manageable, $heldCompanies)) {
            return $this->deny('cannot assign companies outside your access');
        }

        if ($branchIds) {
            $branches = Branch::whereIn('id', $branchIds)->get(['id', 'company_id']);

            foreach ($branches as $branch) {
                if (in_array((int) $branch->id, $heldBranches)) {
                    continue;
                }

                if (!in_array($branch->company_id, $accessible)) {
                    return $this->deny('cannot assign branches outside your access');
                }

                $allowed = $actor->accessibleBranchIds($branch->company_id);
                if (is_array($allowed) && !in_array($branch->id, $allowed)) {
                    return $this->deny('cannot assign branches outside your access');
                }
            }
        }

        return null;
    }

    /**
     * Companies the actor may grant or revoke membership for — only those
     * where they hold unrestricted (company-level) access.
     *
     * @return list<int>
     */
    private function manageableCompanyIds(User $actor): array
    {
        return array_values(array_filter(
            $this->accessibleCompanyIds($actor),
            fn ($companyId) => $actor->hasCompanyAccess((int) $companyId)
        ));
    }

    /**
     * Access pivots on $target the actor may NOT manage — kept untouched
     * by the update sync so a scoped manager edits only the slice they
     * can see. Superadmins manage everything → nothing preserved.
     */
    private function preservedAccessIds(User $actor, User $target, string $kind): array
    {
        if ($actor->isSuperadmin()) {
            return [];
        }

        if ($kind === 'companies') {
            return array_values(array_diff(
                $target->companies()->pluck('companies.id')->all(),
                $this->manageableCompanyIds($actor)
            ));
        }

        $accessible = $this->accessibleCompanyIds($actor);

        return $target->branches()
            ->get(['branches.id', 'branches.company_id'])
            ->reject(fn ($b) => in_array($b->company_id, $accessible)
                && (($allowed = $actor->accessibleBranchIds($b->company_id)) === null
                    || in_array((int) $b->id, $allowed)))
            ->pluck('id')
            ->all();
    }

    /**
     * U9 — last-admin protection. Refuses a mutation that would leave any
     * of the target's companies with zero active admins, or the platform
     * with zero superadmins. Pass $validated for updates; null for delete.
     */
    private function assertNotLastAdmin(User $target, ?array $validated): ?JsonResponse
    {
        $becomingInactive = $validated === null
            || (($validated['status'] ?? 'active') === 'inactive' && $target->status === 'active');

        // Only deactivation/deletion strips a superadmin's access — the
        // flag isn't editable through this endpoint.
        if ($target->is_superadmin && $becomingInactive) {
            $otherSupers = User::where('is_superadmin', true)
                ->where('id', '!=', $target->id)
                ->where('status', 'active')
                ->exists();

            if (! $otherSupers) {
                return $this->deny('cannot remove the platform\'s last superadmin', $target);
            }
        }

        if (! $target->isAdmin()) {
            return null;
        }

        $removingAdmin = $becomingInactive;
        if (! $removingAdmin && $validated !== null) {
            $newRoleCode = Role::find((int) ($validated['role'] ?? 0))?->code;
            $removingAdmin = $newRoleCode !== 'admin';
        }

        if (! $removingAdmin) {
            return null;
        }

        $companyIds = $target->companies()->pluck('companies.id')
            ->merge($target->branches()->pluck('branches.company_id'))
            ->unique();

        if ($companyIds->isEmpty()) {
            return null;
        }

        // users.role historically stored code OR id — match both.
        // F11 — users.role stores role codes only; numeric ids resolve to
        // no role (the migration rewrote legacy rows).
        $adminIdentities = ['admin'];

        foreach ($companyIds as $companyId) {
            $hasOtherAdmin = User::where('status', 'active')
                ->where('id', '!=', $target->id)
                ->whereIn('role', $adminIdentities)
                ->where(function ($q) use ($companyId) {
                    $q->whereHas('companies', fn ($c) => $c->where('companies.id', $companyId))
                        ->orWhereHas('branches', fn ($b) => $b->whereHas(
                            'company',
                            fn ($c) => $c->where('companies.id', $companyId)
                        ));
                })
                ->exists();

            if (! $hasOtherAdmin) {
                return $this->deny('cannot remove the company\'s last administrator', $target);
            }
        }

        return null;
    }

    /**
     * F13 — is this role privileged enough that granting it needs a second
     * pair of eyes? Elevated = the admin bypass tier, or any role carrying
     * a sensitive/exact-match code, a platform-reserved code, or a broad
     * `*.manage` grant. Ordinary working roles assign directly.
     */
    private function roleNeedsApproval(Role $role): bool
    {
        if ($role->code === 'admin') {
            return true;
        }

        $sensitive = (array) config('security.exact_match_permissions', []);

        return $role->permissions->pluck('code')->contains(
            fn ($code) => User::isPlatformReserved($code)
                || in_array($code, $sensitive, true)
                || str_ends_with($code, '.manage')
        );
    }

    /**
     * F13 — approve a queued elevated role grant. The approver must be a
     * different user than the requester (maker ≠ checker), be in scope of
     * the target, and pass the same assignability rules as the requester —
     * re-evaluated now, since the role or the approver's own powers may
     * have changed since the request was filed.
     */
    public function approveRole(User $user): JsonResponse
    {
        if ($deny = $this->assertUserInScope($user)) {
            return $deny;
        }

        if ($deny = $this->assertNotAdminTarget($user, 'approve a role change on')) {
            return $deny;
        }

        if (! $user->pending_role) {
            return response()->json(['message' => __('No pending role change on this user.')], 422);
        }

        if ($user->role_change_requested_by === Auth::id()) {
            return $this->deny('the requester cannot approve their own role change', $user);
        }

        $role = Role::with('permissions')->where('code', $user->pending_role)->first();
        if (! $role) {
            return $this->deny('the pending role no longer exists', $user);
        }

        if ($deny = $this->assertRoleAssignable($role->id, $user)) {
            return $deny;
        }

        $oldValues = $user->getAttributes();

        DB::transaction(function () use ($user, $role, $oldValues) {
            // F14 — re-read under a row lock: a concurrent approve/reject
            // could have cleared (or swapped) the pending grant since the
            // request loaded it.
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $locked->pending_role) {
                abort(422, __('No pending role change on this user.'));
            }

            $locked->forceFill([
                'role' => $role->code,
                'role_expires_at' => $locked->pending_role_expires_at,
                'role_granted_by' => Auth::id(),
                'pending_role' => null,
                'pending_role_expires_at' => null,
                'role_change_requested_by' => null,
                'role_change_requested_at' => null,
            ])->save();

            $this->logAudit('role_approved', $locked, $oldValues, $locked->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __("Role :name approved and granted", ['name' => $role->name]),
            'data' => $user->fresh()->load($this->scopedUserLoads()),
        ]);
    }

    /**
     * F13 — reject/withdraw a queued elevated role grant. Any user-editor
     * (including the requester, who is effectively withdrawing) may do it.
     */
    public function rejectRole(User $user): JsonResponse
    {
        if ($deny = $this->assertUserInScope($user)) {
            return $deny;
        }

        if ($deny = $this->assertNotAdminTarget($user, 'reject a role change on')) {
            return $deny;
        }

        if (! $user->pending_role) {
            return response()->json(['message' => __('No pending role change on this user.')], 422);
        }

        $oldValues = $user->getAttributes();
        $pending = $user->pending_role;

        DB::transaction(function () use ($user, $oldValues, $pending) {
            // F14 — same row lock as approveRole: a racing approve could
            // have already consumed the pending grant.
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $locked->pending_role) {
                abort(422, __('No pending role change on this user.'));
            }

            $locked->forceFill([
                'pending_role' => null,
                'pending_role_expires_at' => null,
                'role_change_requested_by' => null,
                'role_change_requested_at' => null,
            ])->save();

            $this->logAudit('role_rejected', $locked, $oldValues, ['rejected_role' => $pending]);
        });

        return response()->json([
            'message' => __("Pending role :name rejected", ['name' => $pending]),
            'data' => $user->fresh()->load($this->scopedUserLoads()),
        ]);
    }

    /**
     * Clear a login lockout — the explicit unlock affordance. An admin
     * password reset does the same thing; this covers "let them retry the
     * same password" without issuing a new credential.
     */
    public function unlock(User $user): JsonResponse
    {
        if ($user->email === 'admin@pay.com' && ! Auth::user()?->isSuperadmin()) {
            return response()->json(['message' => __('The bootstrap admin can only be managed by the platform owner')], 403);
        }

        if ($deny = $this->assertUserInScope($user)) {
            return $deny;
        }

        if ($deny = $this->assertNotAdminTarget($user, 'unlock')) {
            return $deny;
        }

        if (! $user->locked_until || ! $user->locked_until->isFuture()) {
            return response()->json(['message' => __('This account is not locked.')], 422);
        }

        $oldValues = $user->getAttributes();

        DB::transaction(function () use ($user, $oldValues) {
            $user->forceFill(['failed_login_count' => 0, 'locked_until' => null, 'lockout_count' => 0])->save();
            $this->logAudit('unlocked', $user, $oldValues, $user->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __("Account :name unlocked", ['name' => $user->name]),
            'data' => $user->fresh(),
        ]);
    }

    /**
     * Audit a blocked authorization attempt, then 403.
     */
    private function deny(string $reason, ?User $target = null, ?int $roleId = null): JsonResponse
    {
        AuditLog::create([
            'company_id' => session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'user',
            'action' => 'denied',
            'subject_type' => 'User',
            'subject_id' => $target?->id,
            'subject_name' => $target?->name,
            'description' => 'Blocked user-management action: ' . $reason . ($roleId ? " (role_id={$roleId})" : ''),
            'old_values' => null,
            'new_values' => null,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return response()->json(['message' => __('Forbidden: ') . $reason . '.'], 403);
    }

    private function logAudit(string $action, ?User $user, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        AuditLog::create([
            'company_id' => session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'user',
            'action' => $action,
            'subject_type' => 'User',
            'subject_id' => $user?->id,
            'subject_name' => $subjectName ?? ($user?->name ?? null),
            'description' => $this->buildDescription($action, $user?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $userName): string
    {
        $name = $userName ?? 'Unknown user';

        return match ($action) {
            'created' => "Created user \"{$name}\"",
            'updated' => "Updated user \"{$name}\"",
            'deleted' => "Deleted user \"{$name}\"",
            'viewed' => "Viewed user \"{$name}\"",
            'role_change_requested' => "Requested an elevated role for \"{$name}\" (pending approval)",
            'role_approved' => "Approved a pending role grant for \"{$name}\"",
            'role_rejected' => "Rejected a pending role grant for \"{$name}\"",
            default => "{$action} user \"{$name}\"",
        };
    }
}
