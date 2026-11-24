<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Crm\Models\CrmLifeStage;

class LifeStageController extends Controller
{
    public function index(): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        $payload = Cache::remember('lookup:crm-life-stages:' . sha1(json_encode([
            'company_id' => $companyId,
        ])), now()->addSeconds(60), fn () => [
            'data' => CrmLifeStage::withCount(['contacts' => fn ($q) => $q->where('type', 'lead')])
                ->orderBy('display_order')->get(),
        ]);

        return response()->json($payload);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('crm_life_stages')->where('company_id', $companyId)],
            'display_order' => ['nullable', 'integer', 'min:0'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        $validated['display_order'] ??= (int) CrmLifeStage::max('display_order') + 1;
        $stage = DB::transaction(function () use ($validated) {
            $stage = CrmLifeStage::create($validated);

            if ($stage->is_default) {
                CrmLifeStage::whereKeyNot($stage->id)->update(['is_default' => false]);
            }

            $this->logAudit('created', $stage);

            return $stage;
        });

        return response()->json(['message' => __('Life stage created.'), 'data' => $stage], 201);
    }

    public function update(Request $request, CrmLifeStage $lifeStage): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255', Rule::unique('crm_life_stages')->where('company_id', $companyId)->ignore($lifeStage->id)],
            'display_order' => ['nullable', 'integer', 'min:0'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        $oldValues = $lifeStage->getAttributes();

        DB::transaction(function () use ($lifeStage, $validated, $oldValues) {
            $lifeStage->update($validated);

            if (! empty($validated['is_default'])) {
                CrmLifeStage::whereKeyNot($lifeStage->id)->update(['is_default' => false]);
            }

            $this->logAudit('updated', $lifeStage, $oldValues);
        });

        return response()->json(['message' => __('Life stage updated.'), 'data' => $lifeStage]);
    }

    public function destroy(CrmLifeStage $lifeStage): JsonResponse
    {
        if ($lifeStage->is_default) {
            return response()->json(['message' => __('The default stage cannot be deleted.')], 422);
        }
        if ($lifeStage->contacts()->exists()) {
            return response()->json(['message' => __('Cannot delete a stage assigned to contacts.')], 422);
        }

        DB::transaction(function () use ($lifeStage) {
            $this->logAudit('deleted', $lifeStage);
            $lifeStage->delete();
        });

        return response()->json(['message' => __('Life stage deleted.')]);
    }

    private function logAudit(string $action, CrmLifeStage $stage, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $stage->company_id ?? session('current_company_id'),
            'branch_id' => null, // company-level config — never a branch stamp
            'user_id' => Auth::id(),
            'module' => 'crm_metadata',
            'action' => $action,
            'subject_type' => 'CrmLifeStage',
            'subject_id' => $stage->id,
            'subject_name' => $stage->name,
            'description' => "CRM life stage {$stage->name} {$action}",
            'old_values' => $oldValues,
            'new_values' => $action === 'deleted' ? null : $stage->fresh()->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
