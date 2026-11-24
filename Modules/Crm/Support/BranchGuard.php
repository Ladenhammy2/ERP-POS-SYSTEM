<?php

namespace Modules\Crm\Support;

use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Write-path branch authorization for CRM endpoints.
 *
 * The BelongsToCompany branch scope only restricts READS — a raw
 * `exists` rule on `branch_id` lets a branch-restricted user create a
 * record at any branch in the company (or update one into a branch
 * they cannot see), and explicit null creates a company-level record
 * visible to everyone. Every endpoint accepting `branch_id` must run
 * this check first:
 *
 *  - filled id      → must be inside the user's assigned branches
 *  - explicit null  → company-level target → company users only
 *  - absent on create → restricted users must have a session branch
 *    pinned so BelongsToCompany's hook stamps an accessible location
 */
class BranchGuard
{
    public static function check(Request $request, bool $creating): ?JsonResponse
    {
        if ($request->filled('branch_id')) {
            BranchScope::assertCanAccess((int) $request->input('branch_id'));

            return null;
        }

        if ($request->has('branch_id')) {
            // Explicit null/'' targets a company-level record.
            BranchScope::assertCanViewCompanyLevel();

            return null;
        }

        if ($creating
            && BranchScope::accessibleIds() !== null
            && ! $request->session()->get('current_branch_id')) {
            return response()->json([
                'message' => __('Select a branch first — you cannot create company-level records.'),
                'branch_required' => true,
            ], 422);
        }

        return null;
    }
}
