<?php

namespace App\Support;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * Tenant-scoped validation rules.
 *
 * Plain `exists:table,id` only proves the row exists SOMEWHERE — including
 * another tenant. These helpers constrain the lookup to the session company
 * so a foreign id fails validation instead of slipping through and being
 * written as a cross-tenant foreign key.
 *
 * Fail-closed: with no session company every rule matches nothing.
 */
class TenantRule
{
    /**
     * exists:table,id constrained to the current company — for tables that
     * carry their own company_id column (customers, products, employees, …).
     */
    public static function exists(string $table, string $column = 'id'): Exists
    {
        $rule = Rule::exists($table, $column);
        $companyId = BranchScope::companyId();

        // `where company_id = null` compiles to IS NULL — never match
        // company-less rows; no session company must match nothing.
        return $companyId === null
            ? $rule->where(fn ($q) => $q->whereRaw('1 = 0'))
            : $rule->where('company_id', $companyId);
    }

    /**
     * unique:table,column constrained to the current company — for
     * tenant-owned natural keys (employee_number, code, …). Plain
     * Rule::unique rejects values already used by OTHER tenants and the
     * error gives no hint the conflict lives outside your company.
     *
     * With no session company the rule stays GLOBAL — for uniqueness the
     * safe side is stricter, never weaker: better a false 422 than a
     * cross-tenant write slipping through.
     */
    public static function unique(string $table, string $column = 'id'): Unique
    {
        $rule = Rule::unique($table, $column);
        $companyId = BranchScope::companyId();

        return $companyId === null
            ? $rule
            : $rule->where('company_id', $companyId);
    }

    /**
     * exists:table,id for child tables with no company_id column
     * (sale_items, purchase_order_items, …) — validated through the parent
     * row's company.
     */
    public static function existsForParent(string $table, string $parentTable, string $parentFk, string $column = 'id'): Exists
    {
        $companyId = BranchScope::companyId();
        if ($companyId === null) {
            return Rule::exists($table, $column)->where(fn ($q) => $q->whereRaw('1 = 0'));
        }

        return Rule::exists($table, $column)->where(
            fn ($q) => $q->whereExists(
                fn ($s) => $s->selectRaw('1')
                    ->from($parentTable)
                    ->whereColumn("{$parentTable}.id", "{$table}.{$parentFk}")
                    ->where("{$parentTable}.company_id", $companyId)
            )
        );
    }

    /**
     * exists:table,id for company-owned rows that also carry a branch_id
     * column (employees, payslips, leaves, …). The company pin is the same
     * as exists(); additionally, a branch-restricted caller may only
     * reference rows at one of their accessible branches or company-level
     * (branch_id NULL — shared rows stay usable everywhere).
     *
     * Write paths that accept a request employee_id/… but never load the
     * row through the global branch scope need this — plain exists() lets
     * a restricted user write records against another branch's staff.
     */
    public static function existsForBranch(string $table, string $column = 'id'): Exists
    {
        $rule = static::exists($table, $column);
        $accessible = BranchScope::accessibleIds();

        if ($accessible === null) {
            return $rule;   // unrestricted company member — company pin suffices
        }

        return $rule->where(fn ($q) => $q
            ->whereIn('branch_id', $accessible)
            ->orWhereNull('branch_id'));
    }

    /**
     * 422 when any given id sits on an `is_active = false` row in a
     * company-owned table (products, suppliers, …). `is_active` hides
     * records from pickers but the plain exists rule still accepts them —
     * a crafted request could keep transacting with deactivated parties.
     * This is the enforcement half; apply it where new references are
     * written, never as part of exists() (a document edited after its
     * party was deactivated must stay correctable).
     *
     * $grandfatheredIds tolerates ids already on the document being
     * edited — swapping to an inactive product is refused, keeping a
     * line that was added while the product was still active is not.
     */
    public static function assertActive(string $table, array $ids, array $grandfatheredIds = []): void
    {
        $check = array_diff(
            array_unique(array_filter(array_map('intval', $ids))),
            array_map('intval', $grandfatheredIds)
        );
        if (empty($check)) {
            return;
        }

        $companyId = BranchScope::companyId();
        $inactive = DB::table($table)
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->whereIn('id', $check)
            ->where('is_active', 0)
            ->pluck('name')
            ->all();

        if ($inactive !== []) {
            throw new HttpResponseException(response()->json([
                'message' => __('Inactive records cannot be used: ') . implode(', ', $inactive),
            ], 422));
        }
    }

    /**
     * exists:currencies,code + is_active for NEW currency references.
     *
     * `currencies` is a global table referenced by loose code strings —
     * the exists half rejects nonexistent codes, the active half rejects
     * deactivated ones. $grandfathered tolerates the row's own unchanged
     * code on updates (same convention as assertActive: a record edited
     * after its currency was deactivated must stay correctable).
     */
    public static function currencyCode(?string $grandfathered = null): array
    {
        return [
            Rule::exists('currencies', 'code'),
            function (string $attribute, $value, \Closure $fail) use ($grandfathered) {
                if ($value === $grandfathered) {
                    return;
                }
                if (! DB::table('currencies')->where('code', $value)->where('is_active', true)->exists()) {
                    $fail('The :attribute must reference an active currency.');
                }
            },
        ];
    }

    /**
     * exists:users,id constrained to users attached to the current company —
     * via the company_user pivot or a branch in that company. `users` has no
     * company_id column so the plain exists rule leaks across tenants.
     */
    public static function companyUser(string $column = 'id'): Exists
    {
        $companyId = BranchScope::companyId();
        if ($companyId === null) {
            return Rule::exists('users', $column)->where(fn ($q) => $q->whereRaw('1 = 0'));
        }

        return Rule::exists('users', $column)->where(function ($q) use ($companyId) {
            $q->whereExists(fn ($s) => $s->selectRaw('1')
                    ->from('company_user')
                    ->whereColumn('company_user.user_id', 'users.id')
                    ->where('company_user.company_id', $companyId))
              ->orWhereExists(fn ($s) => $s->selectRaw('1')
                    ->from('branch_user')
                    ->join('branches', 'branches.id', '=', 'branch_user.branch_id')
                    ->whereColumn('branch_user.user_id', 'users.id')
                    ->where('branches.company_id', $companyId));
        });
    }
}
