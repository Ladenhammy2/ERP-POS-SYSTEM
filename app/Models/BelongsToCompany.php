<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Auth;

trait BelongsToCompany
{
    /**
     * Whether a branch-restricted user may also see company-level (NULL
     * branch_id) rows of this model. Shared masters (products, customers,
     * suppliers, catalog tables) keep the default true; transactional
     * models override to false so each branch only sees its own data.
     */
    protected static function branchScopeIncludesSharedRows(): bool
    {
        return true;
    }

    protected static function bootBelongsToCompany(): void
    {
        // ------------------------------------------------------------------
        // Company scope — always filter by the company in session.
        // ------------------------------------------------------------------
        static::addGlobalScope('company', function (Builder $builder) {
            $companyId = \App\Support\BranchScope::companyId();
            if ($companyId) {
                $builder->where($builder->getModel()->getTable() . '.company_id', $companyId);
            } elseif (!app()->runningInConsole()) {
                $builder->whereRaw('1 = 0');
            }
        });

        // ------------------------------------------------------------------
        // Branch scope — restrict records by branch_id based on user access.
        //
        //  - Admin / company-level user: NO branch filter (sees all branches
        //    + company-level NULL rows).
        //  - Branch-only user: restricted to their assigned branches.
        //  - When a specific branch is selected in session (UI filter),
        //    narrow further to that single branch.
        // ------------------------------------------------------------------
        static::addGlobalScope('branch', function (Builder $builder) {
            $companyId = \App\Support\BranchScope::companyId();
            $user = Auth::user();

            $table = $builder->getModel()->getTable();
            $columns = \Schema::getColumnListing($table);

            if (!in_array('branch_id', $columns)) {
                return; // Table has no branch_id column — nothing to scope.
            }

            // Request-scoped filter context (set via BranchScope::applyContext
            // on endpoints that accept ?company_id=/?branch_id=) takes
            // precedence over the session branch.
            //
            // A single selected branch narrows the view, but shared masters
            // (products, customers, suppliers …) keep their company-level
            // NULL rows — otherwise a branch-pinned user (e.g. a cashier
            // auto-scoped to their one permitted location) could never see
            // the shared catalogue needed to transact.
            $narrowToBranch = function (Builder $builder, int|string $branchId) use ($table) {
                if ((int) $branchId === 0) {
                    // Company-level pseudo location — NULL rows only.
                    $builder->whereNull($table . '.branch_id');
                    return;
                }
                if (static::branchScopeIncludesSharedRows()) {
                    $builder->where(function ($q) use ($table, $branchId) {
                        $q->where($table . '.branch_id', $branchId)
                            ->orWhereNull($table . '.branch_id');
                    });
                } else {
                    $builder->where($table . '.branch_id', $branchId);
                }
            };

            $request = request();
            if ($request->attributes->has(\App\Support\BranchScope::COMPANY_ATTR)) {
                $branchId = \App\Support\BranchScope::resolvedBranchId($request);
                if ($branchId !== null) {
                    $narrowToBranch($builder, $branchId);
                    return;
                }
            } else {
                // If a specific branch is selected in session, filter to that
                // branch — unless the request explicitly asked for the
                // accessible union (?branch_id=all).
                $sessionBranchId = Session::get('current_branch_id');
                if ($sessionBranchId
                    && ! $request->attributes->get(\App\Support\BranchScope::ALL_BRANCHES_ATTR)) {
                    $narrowToBranch($builder, $sessionBranchId);
                    return;
                }
            }

            // No branch selected in session — apply user access level.
            if (!$user || !$companyId) {
                return; // No user/company context — let company scope handle it.
            }

            if ($user->isSuperadmin() || $user->hasCompanyAccess($companyId)) {
                // Company-level user: sees all branches + NULL (company-level).
                return;
            }

            // Branch-only user: restrict to assigned branches. Company-level
            // (NULL branch_id) rows are shared only on models that opt in —
            // masters like products/customers stay company-wide while
            // transactional models keep each branch's data isolated.
            $branchIds = $user->accessibleBranchIds($companyId);

            if (empty($branchIds)) {
                // No branch access at all.
                $builder->whereRaw('1 = 0');
            } elseif (static::branchScopeIncludesSharedRows()) {
                $builder->where(function ($q) use ($table, $branchIds) {
                    $q->whereIn($table . '.branch_id', $branchIds)
                      ->orWhereNull($table . '.branch_id');
                });
            } else {
                $builder->whereIn($table . '.branch_id', $branchIds);
            }
        });

        // ------------------------------------------------------------------
        // Auto-fill company_id and branch_id on create.
        // ------------------------------------------------------------------
        static::creating(function ($model) {
            if (!$model->company_id) {
                $companyId = Session::get('current_company_id');
                if ($companyId) {
                    $model->company_id = $companyId;
                }
            }

            // Only set branch_id if it's not already explicitly provided
            // (including explicit null for company-level records) and the
            // table actually has the column — models like crm_settings
            // carry company_id only.
            if (!array_key_exists('branch_id', $model->getAttributes())
                && in_array('branch_id', \Schema::getColumnListing($model->getTable()))) {
                $branchId = Session::get('current_branch_id');

                // No session branch — a user restricted to exactly one branch
                // defaults to it instead of creating a company-level (NULL) row.
                if (!$branchId) {
                    $user = Auth::user();
                    $companyId = Session::get('current_company_id');

                    if ($user && $companyId && !$user->isSuperadmin() && !$user->hasCompanyAccess($companyId)) {
                        $accessible = $user->accessibleBranchIds($companyId);
                        if (is_array($accessible) && count($accessible) === 1) {
                            $branchId = $accessible[0];
                        }
                    }
                }

                if ($branchId) {
                    $model->branch_id = $branchId;
                }
            }
        });

        // ------------------------------------------------------------------
        // R2 — tenant-drift guardrail. company_id is fillable on tenant
        // models (services stamp it explicitly), so a write path that feeds
        // raw request input could smuggle a foreign tenant id. Inside a
        // tenant HTTP context, the request's resolved company is the only
        // legal value:
        //  - creating with a mismatched company_id → normalized to context;
        //  - updating that re-dirties company_id → reverted to the row's own.
        // Exempt: no context company (portal/device/registration requests
        // where the subject carries the pin) and the superadmin, who may
        // deliberately write into a chosen tenant. branch_id stays a
        // legitimate input — its validation lives in BranchScope::assert* /
        // writableBranchId at the controller layer.
        // ------------------------------------------------------------------
        $normalizeCompany = function ($model, bool $creating) {
            $contextCompany = \App\Support\BranchScope::companyId();
            if (! $contextCompany) {
                return;
            }
            // No authenticated actor → no tenant to anchor normalization
            // to (public paths, fixtures, unauthenticated flows). The
            // superadmin is exempt — it deliberately writes into chosen
            // tenants.
            $user = Auth::user();
            if (! $user || $user->isSuperadmin()) {
                return;
            }
            if ($creating) {
                if ($model->company_id && (int) $model->company_id !== (int) $contextCompany) {
                    \Illuminate\Support\Facades\Log::warning('tenant-scope: normalized foreign company_id on create', [
                        'model' => get_class($model),
                        'attempted_company_id' => $model->company_id,
                        'context_company_id' => $contextCompany,
                        'user_id' => $user?->id,
                    ]);
                    $model->company_id = $contextCompany;
                }
            } elseif ($model->isDirty('company_id')) {
                \Illuminate\Support\Facades\Log::warning('tenant-scope: reverted company_id drift on update', [
                    'model' => get_class($model),
                    'model_id' => $model->getKey(),
                    'attempted_company_id' => $model->company_id,
                    'original_company_id' => $model->getOriginal('company_id'),
                    'user_id' => $user?->id,
                ]);
                $model->company_id = $model->getOriginal('company_id');
            }
        };

        static::creating(fn ($model) => $normalizeCompany($model, true));
        static::updating(fn ($model) => $normalizeCompany($model, false));
    }
}
