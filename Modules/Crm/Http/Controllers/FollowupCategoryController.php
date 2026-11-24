<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Crm\Models\CrmFollowupCategory;

class FollowupCategoryController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => CrmFollowupCategory::withCount('followups')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('crm_followup_categories')->where('company_id', $companyId)],
            'color_code' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $category = DB::transaction(function () use ($validated) {
            $category = CrmFollowupCategory::create($validated);
            $this->logAudit('created', $category);

            return $category;
        });

        return response()->json(['message' => __('Category created.'), 'data' => $category], 201);
    }

    public function update(Request $request, CrmFollowupCategory $followupCategory): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255', Rule::unique('crm_followup_categories')->where('company_id', $companyId)->ignore($followupCategory->id)],
            'color_code' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $oldValues = $followupCategory->getAttributes();

        DB::transaction(function () use ($followupCategory, $validated, $oldValues) {
            $followupCategory->update($validated);
            $this->logAudit('updated', $followupCategory, $oldValues);
        });

        return response()->json(['message' => __('Category updated.'), 'data' => $followupCategory]);
    }

    public function destroy(CrmFollowupCategory $followupCategory): JsonResponse
    {
        if ($followupCategory->followups()->exists()) {
            return response()->json(['message' => __('Cannot delete a category used by follow-ups.')], 422);
        }

        DB::transaction(function () use ($followupCategory) {
            $this->logAudit('deleted', $followupCategory);
            $followupCategory->delete();
        });

        return response()->json(['message' => __('Category deleted.')]);
    }

    private function logAudit(string $action, CrmFollowupCategory $category, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $category->company_id ?? session('current_company_id'),
            'branch_id' => null, // company-level config — never a branch stamp
            'user_id' => Auth::id(),
            'module' => 'crm_metadata',
            'action' => $action,
            'subject_type' => 'CrmFollowupCategory',
            'subject_id' => $category->id,
            'subject_name' => $category->name,
            'description' => "CRM follow-up category {$category->name} {$action}",
            'old_values' => $oldValues,
            'new_values' => $action === 'deleted' ? null : $category->fresh()->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
