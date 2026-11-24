<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Crm\Models\CrmSource;

class SourceController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => CrmSource::withCount('contacts')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('crm_sources')->where('company_id', $companyId)],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $source = DB::transaction(function () use ($validated) {
            $source = CrmSource::create($validated);
            $this->logAudit('created', $source);

            return $source;
        });

        return response()->json(['message' => __('Source created.'), 'data' => $source], 201);
    }

    public function update(Request $request, CrmSource $source): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('crm_sources')->where('company_id', $companyId)->ignore($source->id)],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $source->getAttributes();

        DB::transaction(function () use ($source, $validated, $oldValues) {
            $source->update($validated);
            $this->logAudit('updated', $source, $oldValues);
        });

        return response()->json(['message' => __('Source updated.'), 'data' => $source]);
    }

    public function destroy(CrmSource $source): JsonResponse
    {
        if ($source->contacts()->exists()) {
            return response()->json(['message' => __('Cannot delete a source assigned to contacts.')], 422);
        }

        DB::transaction(function () use ($source) {
            $this->logAudit('deleted', $source);
            $source->delete();
        });

        return response()->json(['message' => __('Source deleted.')]);
    }

    private function logAudit(string $action, CrmSource $source, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $source->company_id ?? session('current_company_id'),
            'branch_id' => null, // company-level config — never a branch stamp
            'user_id' => Auth::id(),
            'module' => 'crm_metadata',
            'action' => $action,
            'subject_type' => 'CrmSource',
            'subject_id' => $source->id,
            'subject_name' => $source->name,
            'description' => "CRM source {$source->name} {$action}",
            'old_values' => $oldValues,
            'new_values' => $action === 'deleted' ? null : $source->fresh()->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
