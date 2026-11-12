<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Models\HRMbot\Department;
use App\Models\HRMbot\Employee;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use Illuminate\Support\Facades\Auth;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes, MustVerifyEmail;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'phone',
        'role',
        'role_expires_at',
        'status',
        'department_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_verification_required' => 'boolean',
            'password' => 'hashed',
            'is_superadmin' => 'boolean',
            'force_password_change' => 'boolean',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'role_expires_at' => 'datetime',
            'pending_role_expires_at' => 'datetime',
            'role_change_requested_at' => 'datetime',
        ];
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function companies()
    {
        return $this->belongsToMany(Company::class);
    }

    public function branches()
    {
        return $this->belongsToMany(Branch::class, 'branch_user');
    }

    /**
     * Does this user have company-level access (sees all branches + company-level data)?
     *
     * Semantics: `company_user` marks tenant membership; `branch_user` rows are
     * the permitted locations. Whenever the user has branch rows inside a
     * company they are restricted to exactly those — even if they are also a
     * company member. Admins pass unconditionally.
     */
    public function hasCompanyAccess(int $companyId): bool
    {
        return $this->companyAccessCache[$companyId] ??= (
            $this->isSuperadmin()
            || (
                ! $this->branches()->where('branches.company_id', $companyId)->exists()
                && $this->companies()->where('companies.id', $companyId)->exists()
            )
        );
    }

    /**
     * Which branch IDs can this user see for a given company?
     * Returns null if the user has company-level access (all branches).
     * Returns an array of branch IDs if the user is branch-only.
     * Returns an empty array if the user has no access at all.
     */
    public function accessibleBranchIds(int $companyId): ?array
    {
        if (! array_key_exists($companyId, $this->accessibleBranchIdsCache)) {
            $this->accessibleBranchIdsCache[$companyId] = $this->hasCompanyAccess($companyId)
                ? null // null = all branches, no restriction
                : $this->branches()
                    ->where('branches.company_id', $companyId)
                    ->pluck('branches.id')
                    ->toArray();
        }

        return $this->accessibleBranchIdsCache[$companyId];
    }

    /**
     * Companies this user can operate in — direct memberships plus the
     * companies of any assigned branches, so a branch-only user still
     * lands inside their branch's tenant. Superadmins see every tenant.
     */
    public function accessibleCompanies()
    {
        if ($this->isSuperadmin()) {
            // Attached tenants sort first — the seeder pins the platform
            // owner to the default company, so login and pickers start
            // there even after renames reshuffle alphabetical order.
            $attachedIds = $this->companies()->pluck('companies.id')->all();

            return Company::orderBy('name', 'asc')->get()
                ->sortBy(fn (Company $company) => in_array($company->id, $attachedIds, true) ? 0 : 1)
                ->values();
        }

        return $this->companies()->get()
            ->merge(
                $this->branches()->with('company')->get()
                    ->pluck('company')
                    ->filter()
            )
            ->unique('id')
            // Suspended tenants leave the member's world entirely —
            // pickers, switcher, api/user, login payloads all derive
            // from this list. Superadmins keep full access above.
            ->where('is_active', true)
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /**
     * Role row joined on the stored CODE (users.role → roles.code).
     * Used to expose role_id to the user form's id-keyed select.
     */
    public function roleModel()
    {
        return $this->belongsTo(Role::class, 'role', 'code');
    }

    /**
     * F8 — a time-boxed grant lapses silently: once role_expires_at is in
     * the past the user resolves as if they hold no role at all.
     */
    public function roleGrantExpired(): bool
    {
        return $this->role_expires_at !== null && $this->role_expires_at->isPast();
    }

    /**
     * The user's role record. `role` stores the role code — the legacy
     * numeric-id fallback was dropped in F11 (a migration rewrites old rows).
     */
    public function resolvedRole(): ?Role
    {
        if ($this->resolvedRole === null) {
            $role = $this->roleGrantExpired()
                ? null
                : Role::with('permissions')->where('code', $this->role)->first();

            // F2 — a company-owned role only resolves for members of that
            // company; a foreign-tenant role grants nothing.
            if ($role && $role->company_id !== null && ! $this->isSuperadmin()) {
                $role = $this->accessibleCompanies()->pluck('id')->contains($role->company_id)
                    ? $role
                    : false;
            }

            $this->resolvedRole = $role ?? false;
        }

        return $this->resolvedRole ?: null;
    }

    public function isAdmin(): bool
    {
        if ($this->roleGrantExpired()) {
            return false;
        }

        return $this->role === 'admin' || $this->resolvedRole()?->code === 'admin';
    }

    /**
     * Platform owner — global company access across every tenant. This is
     * what `role === 'admin'` used to grant; company admins stay powerful
     * inside their own tenant but can no longer cross tenants.
     */
    public function isSuperadmin(): bool
    {
        return (bool) $this->is_superadmin;
    }

    /**
     * Permission codes granted via the user's role.
     *
     * @return list<string>
     */
    public function permissionCodes(): array
    {
        if ($this->permissionCodes === null) {
            // F4 — an inactive role grants nothing; permission status is
            // filtered too. Deactivating a role now actually revokes.
            $role = $this->resolvedRole();

            $codes = ($role && $role->status === 'active')
                ? $role->permissions->where('status', 'active')->pluck('code')->all()
                : [];

            // F18 — platform-reserved codes are inert on any non-superadmin
            // account, even if a role row grants them.
            if (! $this->isSuperadmin()) {
                $codes = array_values(array_filter(
                    $codes,
                    fn ($code) => ! self::isPlatformReserved($code)
                ));
            }

            $this->permissionCodes = $codes;
        }

        return $this->permissionCodes;
    }

    /**
     * Does the user have ANY of the given permission codes?
     *
     * A `{namespace}.manage` code satisfies any permission inside that
     * namespace (e.g. `sales.manage` covers `sales.view`, `sales.edit`,
     * `sales.drafts.create`) — EXCEPT codes listed in
     * config('security.exact_match_permissions'), which are dangerous
     * enough to demand an explicit grant. Admins pass unconditionally.
     */
    public function hasPermission(string|array $codes): bool
    {
        if ($this->isSuperadmin()) {
            return true;
        }

        $codes = (array) $codes;

        // F18 — the admin bypass covers tenant permissions only; platform
        // codes (backups, tenant provisioning, permission-definition CRUD)
        // are reserved to the platform owner.
        if ($this->isAdmin()) {
            foreach ($codes as $code) {
                if (! self::isPlatformReserved($code)) {
                    return true;
                }
            }

            return false;
        }

        $granted = $this->permissionCodes();
        $exactOnly = (array) config('security.exact_match_permissions', []);

        foreach ($codes as $code) {
            if (self::isPlatformReserved($code)) {
                continue;
            }

            if (in_array($code, $granted, true)) {
                return true;
            }

            // F6 — sensitive codes are never implied by a .manage grant.
            if (in_array($code, $exactOnly, true)) {
                continue;
            }

            $parts = explode('.', $code);
            for ($i = 1; $i < count($parts); $i++) {
                if (in_array(implode('.', array_slice($parts, 0, $i)) . '.manage', $granted, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Is this code platform-reserved (superadmin-only, never tenant-held)?
     * 'ns.*' entries cover the whole namespace; bare entries match exactly.
     */
    public static function isPlatformReserved(string $code): bool
    {
        foreach ((array) config('security.platform_permissions', []) as $pattern) {
            if (str_ends_with($pattern, '*')) {
                if (str_starts_with($code, rtrim($pattern, '*'))) {
                    return true;
                }
            } elseif ($code === $pattern) {
                return true;
            }
        }

        return false;
    }

    /** @var Role|false|null */
    protected $resolvedRole = null;

    /** @var list<string>|null */
    protected $permissionCodes = null;

    /** @var array<int, bool> */
    protected $companyAccessCache = [];

    /** @var array<int, array<int>|null> */
    protected $accessibleBranchIdsCache = [];
}
