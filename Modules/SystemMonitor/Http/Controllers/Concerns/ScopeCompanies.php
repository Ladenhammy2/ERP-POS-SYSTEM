<?php

namespace Modules\SystemMonitor\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Role-aware company scoping for monitor reads. All queries use DB::table
 * with explicit company conditions — never session global scopes — because
 * the superadmin views across companies and presence data is system-level.
 *
 *  - superadmin: all companies, narrowed by ?company_id=
 *  - everyone else: the session company only
 */
trait ScopeCompanies
{
    private function scopeCompanyIds(Request $request): ?array
    {
        $user = $request->user();

        if ($user?->isSuperadmin()) {
            $filter = $request->integer('company_id') ?: null;

            return $filter ? [$filter] : null; // null = all companies
        }

        $companyId = session('current_company_id');

        return $companyId ? [$companyId] : [];
    }

    /**
     * EXISTS condition: "the session's user holds a company_user row or a
     * branch inside one of the in-scope companies" — the membership
     * fallback for sessions with no presence row yet. branch_user has no
     * company_id, so membership resolves through the branches table.
     *
     * @param \Illuminate\Database\Query\Builder $q     where group to fill
     * @param array<int,int>                      $companies in-scope ids
     * @param string                              $userCol  qualified user column
     */
    private function whereSessionMember($q, array $companies, string $userCol): void
    {
        $q->whereExists(fn ($e) => $e->select(DB::raw(1))->from('company_user')
            ->whereColumn('company_user.user_id', $userCol)
            ->whereIn('company_user.company_id', $companies))
          ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('branch_user')
            ->join('branches', 'branches.id', '=', 'branch_user.branch_id')
            ->whereColumn('branch_user.user_id', $userCol)
            ->whereIn('branches.company_id', $companies));
    }

    /**
     * Branch ids the viewer may see within the scoped company.
     *
     *  - null  → no branch filter (superadmin or unrestricted company user
     *            with no explicit pick)
     *  - []    → restricted viewer with no accessible branches (fail closed)
     *  - [ids] → restricted viewer's accessible ids, possibly narrowed by a
     *            valid ?branch_id= pick; 0 in the list = include NULL rows
     *            (head-office/company-level data — only ever produced for
     *            unrestricted viewers, restricted viewers never see NULLs)
     */
    private function scopeBranchIds(Request $request): ?array
    {
        $requested = $request->filled('branch_id') && $request->input('branch_id') !== 'all'
            ? $request->integer('branch_id') : null;

        $user = $request->user();
        if ($user?->isSuperadmin()) {
            return $requested === null ? null : [$requested];
        }

        $companyId = session('current_company_id');
        if (! $companyId) {
            return [];
        }

        $accessible = $user?->accessibleBranchIds($companyId); // null = unrestricted
        if ($accessible === null) {
            return $requested === null ? null : [$requested];
        }

        if ($requested === null) {
            return $accessible;
        }

        return in_array($requested, $accessible, true) ? [$requested] : [-1];
    }

    /**
     * Apply a branch-id set to a query. The list may contain 0 meaning
     * "rows whose branch column is NULL" (head office). An empty or {-1}
     * list matches nothing.
     */
    private function applyBranchScope($query, ?array $branchIds, string $column): void
    {
        if ($branchIds === null) {
            return;
        }

        $nullOk = in_array(0, $branchIds, true);
        $ids = array_values(array_filter($branchIds, fn ($i) => $i !== 0));

        $query->where(function ($q) use ($column, $ids, $nullOk) {
            if ($ids) {
                $q->whereIn($column, $ids);
                if ($nullOk) {
                    $q->orWhereNull($column);
                }
            } elseif ($nullOk) {
                $q->whereNull($column);
            } else {
                $q->whereRaw('1 = 0');
            }
        });
    }
}
