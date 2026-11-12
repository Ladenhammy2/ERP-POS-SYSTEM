<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'description',
        'status',
        'company_id',
    ];

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class);
    }

    /**
     * Owning tenant. NULL = platform-owned role (system + shared
     * templates) — the column the visibility/writability checks read.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Roles visible to an actor: platform-owned roles (company_id NULL —
     * system roles + shared templates) plus roles owned by any company the
     * actor belongs to. Superadmins see everything.
     */
    public function scopeVisibleTo($query, User $user)
    {
        if ($user->isSuperadmin()) {
            return $query;
        }

        return $query->whereNull('company_id')
            ->orWhereIn('company_id', $user->accessibleCompanies()->pluck('id'));
    }

    /**
     * May the actor edit/delete/sync permissions on this role?
     * Platform-owned roles are superadmin-only; company roles are
     * company-LEVEL config (the catalog powers every holder tenant-wide)
     * so mutation requires UNRESTRICTED membership — a branch-restricted
     * manager's grant catalog isn't theirs to rewrite.
     */
    public function isWritableBy(User $user): bool
    {
        if ($user->isSuperadmin()) {
            return true;
        }

        return $this->company_id !== null && $user->hasCompanyAccess($this->company_id);
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
