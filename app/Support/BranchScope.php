<?php

namespace App\Support;

use App\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

/**
 * Branch restriction for queries that bypass the BelongsToCompany global
 * scope (DB::table, withoutGlobalScopes, ledger/report builders).
 *
 * Semantics:
 *  - admin / company-level user → unrestricted (null).
 *  - user with branch rows in the session company → restricted to those ids.
 *  - an explicit ?branch_id= or the session's current branch narrows to a
 *    single branch and is validated against the user's access.
 */
class BranchScope
{
    /**
     * Request attribute key holding the resolved company id when an
     * endpoint opts into ?company_id= filtering via applyContext().
     * The BelongsToCompany global scopes prefer it over the session so
     * filter-style requests can target another accessible company
     * without mutating session state.
     */
    public const COMPANY_ATTR = 'branch_scope_company_id';

    /**
     * The company context for the current query — the request-scoped
     * filter (when applyContext ran) or the session company.
     */
    public static function companyId(): ?int
    {
        $request = request();
        $attr = $request ? $request->attributes->get(self::COMPANY_ATTR) : null;
        if ($attr !== null) {
            return (int) $attr;
        }

        $session = Session::get('current_company_id');
        return $session ? (int) $session : null;
    }

    /**
     * Resolve the effective company for a request: an explicit
     * ?company_id= validated against the user's accessible companies
     * (admins may use any), else the session company. 403 on a company
     * the user cannot access.
     */
    public static function resolvedCompanyId(?Request $request = null): ?int
    {
        $request = $request ?: request();

        if ($request && $request->filled('company_id')) {
            $id = (int) $request->input('company_id');
            $user = Auth::user();
            if ($user && ! $user->isSuperadmin()) {
                abort_unless(
                    $user->accessibleCompanies()->contains('id', $id),
                    403,
                    'You do not have access to this company'
                );
            }

            return $id;
        }

        $session = Session::get('current_company_id');
        return $session ? (int) $session : null;
    }

    /**
     * Opt a request into ?company_id=/?branch_id= filtering: resolves and
     * validates the company, then stashes it on the request so the
     * BelongsToCompany global scopes and BranchScope helpers all follow.
     * Returns the resolved company id.
     */
    public static function applyContext(Request $request): ?int
    {
        $companyId = static::resolvedCompanyId($request);
        $request->attributes->set(self::COMPANY_ATTR, $companyId);

        return $companyId;
    }

    /**
     * Branch ids the current user may see in the session company.
     * null = unrestricted, [] = no access at all.
     *
     * @return list<int>|null
     */
    public static function accessibleIds(): ?array
    {
        $user = Auth::user();
        $companyId = static::companyId();

        if (! $user || ! $companyId) {
            return null;
        }

        return $user->accessibleBranchIds($companyId);
    }

    /**
     * Throw 403 when the given branch is outside the current user's
     * access or outside the session company. Unrestricted users pass.
     */
    public static function assertCanAccess(int|string|null $branchId): void
    {
        if (! $branchId) {
            return;
        }

        $branchId = (int) $branchId;
        $companyId = static::companyId();

        $branch = Branch::find($branchId);
        abort_unless($branch && $companyId && $branch->company_id == $companyId, 403, __('Branch not found in this company'));

        $ids = static::accessibleIds();
        abort_if($ids !== null && ! in_array($branchId, $ids, true), 403, 'You do not have access to this branch');
    }

    /**
     * Throw 403 when the current user is branch-restricted — only users
     * with unrestricted company access may view company-level
     * (branch_id NULL) records via the ?branch_id=0 convention.
     */
    public static function assertCanViewCompanyLevel(): void
    {
        abort_if(static::accessibleIds() !== null, 403, 'You do not have access to company-level records');
    }

    /**
     * Gate a mutation by the SUBJECT's branch — NULL means company-level
     * config and requires unrestricted company access; a real branch id
     * must be inside the actor's slice. For scope-bound models the second
     * half is belt-and-braces (the global scope already hid the row), but
     * it also covers unscoped service/console writes.
     */
    public static function assertWritable(?int $branchId): void
    {
        if ($branchId === null) {
            static::assertCanViewCompanyLevel();
        } else {
            static::assertCanAccess($branchId);
        }
    }

    /**
     * Request attribute set when the filter explicitly selects "All
     * Branches" (?branch_id=all). Marks the accessible-union view so the
     * session's pinned branch must not re-narrow the query.
     */
    public const ALL_BRANCHES_ATTR = 'scope_all_branches';

    /**
     * Normalize ?branch_id=all into the ALL_BRANCHES_ATTR flag and strip
     * the param. Manual `filled('branch_id')` / (int) cast consumers then
     * see "no explicit filter" instead of misfiring (int)'all' === 0 as
     * the Head Office narrow — while the flag preserves "explicit union"
     * for resolvedBranchId() and the model scope.
     */
    public static function normalizeBranchParam(Request $request): void
    {
        if ($request->input('branch_id') === 'all') {
            $request->attributes->set(self::ALL_BRANCHES_ATTR, true);
            $request->query->remove('branch_id');
            $request->request->remove('branch_id');
        }
    }

    /**
     * The single branch the current context is narrowed to — an explicit
     * ?branch_id= or the session's current branch, validated against the
     * user's access and the session company. null = no single branch.
     */
    public static function resolvedBranchId(?Request $request = null): ?int
    {
        // Explicit "All Branches" — union view, session branch must not narrow.
        $req = $request ?? request();
        if ($req->attributes->get(self::ALL_BRANCHES_ATTR)) {
            return null;
        }

        if ($request) {
            if ($request->has('branch_id')) {
                $raw = $request->input('branch_id');
                // 'all' explicitly selects the accessible union — the
                // session's branch narrowing must not apply.
                if ($raw === 'all') {
                    return null;
                }
                if ($raw !== null && $raw !== '') {
                    $branchId = (int) $raw;
                    // 0 is the company-level pseudo location ("Head Office") —
                    // constrain() maps it to a whereNull narrow.
                    if ($branchId === 0) {
                        static::assertCanViewCompanyLevel();
                        return 0;
                    }
                    static::assertCanAccess($branchId);
                    return $branchId;
                }
            }

            // An explicit company filter means the session branch (which
            // may belong to a different company) must not narrow the view.
            if ($request->filled('company_id')) {
                return null;
            }
        }

        $sessionBranch = Session::get('current_branch_id');
        if ($sessionBranch) {
            static::assertCanAccess((int) $sessionBranch);
            return (int) $sessionBranch;
        }

        return null;
    }

    /**
     * Resolve the branch to stamp on a document being created or updated
     * (sales, quotations, proformas, purchases, adjustments).
     *
     * Contract for the submitted `branch_id` field:
     *   - absent / null / ''   → $default (session working location on
     *     create; the record's own branch on update)
     *   - '0' / 0              → explicit Head Office → null, gated by
     *     assertCanViewCompanyLevel() so restricted users 403
     *   - positive id          → assertCanAccess() then the id
     */
    public static function writableBranchId(Request $request, ?int $default = null): ?int
    {
        if (! $request->filled('branch_id')) {
            return $default;
        }

        $id = (int) $request->input('branch_id');
        if ($id === 0) {
            static::assertCanViewCompanyLevel();
            return null;
        }

        static::assertCanAccess($id);
        return $id;
    }

    /**
     * Pre-validation normalization for form posts whose branch pickers
     * submit the company-level pseudo location (id 0 = "Head Office" →
     * branch_id NULL — the same contract writableBranchId() enforces).
     * Merge BEFORE $request->validate() so `nullable|exists:branches`
     * accepts Head Office while `required|exists:branches` still rejects
     * it — each controller's own required/nullable policy is preserved.
     * Restricted users 403 like any company-level write.
     */
    public static function normalizeBranchField(Request $request): void
    {
        $raw = $request->input('branch_id');
        if ($raw !== null && is_numeric($raw) && (int) $raw === 0) {
            static::assertCanViewCompanyLevel();
            $request->merge(['branch_id' => null]);
        }
    }

    /**
     * Apply the effective branch constraint to a raw or Eloquent query.
     *
     * $narrowTo may be:
     *   - a Request: uses ?branch_id= (validated) else the session branch
     *   - an int/string branch id: trusted single-branch narrow (caller must
     *     pass a validated id, e.g. from resolvedBranchId() or a loaded record)
     *   - null: session branch, else the user's accessible set
     *
     * With no single-branch narrow, restricted users get whereIn(accessible)
     * — unrestricted users get no filter. $includeSharedRows additionally
     * lets company-level (NULL) rows through for shared masters.
     */
    public static function constrain($query, string $column, int|string|Request|null $narrowTo = null, bool $includeSharedRows = false): void
    {
        $branchId = $narrowTo instanceof Request
            ? static::resolvedBranchId($narrowTo)
            : ($narrowTo !== null ? (int) $narrowTo : static::resolvedBranchId());
        if ($branchId === 0) {
            // Company-level narrow — "Head Office" rows carry NULL branch_id.
            $query->whereNull($column);
            return;
        }
        if ($branchId !== null) {
            $query->where($column, $branchId);
            return;
        }

        $ids = static::accessibleIds();

        if ($ids === null) {
            return; // unrestricted
        }

        if ($ids === []) {
            $query->whereRaw('1 = 0');
            return;
        }

        if ($includeSharedRows) {
            $query->where(function ($q) use ($column, $ids) {
                $q->whereIn($column, $ids)->orWhereNull($column);
            });
        } else {
            $query->whereIn($column, $ids);
        }
    }
}
