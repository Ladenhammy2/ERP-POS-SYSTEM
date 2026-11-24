<?php

namespace Modules\Repair\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Repair\Models\RepBrand;
use Modules\Repair\Models\RepDeviceModel;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Services\RepairAudit;
use App\Support\TableParams;

class BrandController extends Controller
{
    use ExportsTable;
    use SortsTable;

    protected function indexExportColumns(): array
    {
        return [
            ['key' => 'name', 'label' => __('Brand')],
            ['key' => 'category', 'label' => __('Category')],
            ['key' => 'models_count', 'label' => __('Models')],
            ['label' => __('Status'), 'value' => fn ($row) => $row->is_active ? __('Active') : __('Inactive')],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = RepBrand::query()->withCount('models');

        if ($search = trim((string) $request->get('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'name' => 'rep_brands.name',
            'category' => 'rep_brands.category',
            'models_count' => 'models_count',
            'is_active' => 'rep_brands.is_active',
        ], 'rep_brands.name', 'asc');

        if ($resp = $this->maybeExport($request, $query, $this->indexExportColumns(), 'repair-brands', 'Repair Brands')) {
            return $resp;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 15)));
    }

    public function store(Request $request): JsonResponse
    {
        // Brands/models are shared masters — a restricted holder of
        // repair.brands.manage must not reconfigure the whole catalog.
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $exists = RepBrand::where('name', $validated['name'])->exists();
        if ($exists) {
            return response()->json(['message' => __('A brand with this name already exists.')], 422);
        }

        $brand = DB::transaction(function () use ($validated) {
            $brand = RepBrand::create($validated);
            RepairAudit::log('brand_created', $brand, "Brand '{$brand->name}' created", null, $brand->getAttributes(), 'Brand', $brand->name);

            return $brand;
        });

        return response()->json([
            'message' => __('Brand created.'),
            'data' => $brand,
        ], 201);
    }

    public function update(Request $request, RepBrand $brand): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        DB::transaction(function () use ($brand, $validated) {
            // Deactivating a brand in use hides it from pickers while old
            // jobs still reference it — keep it active.
            if (array_key_exists('is_active', $validated) && ! $validated['is_active'] && $brand->is_active
                && RepJobSheet::withoutGlobalScopes()->where('company_id', $brand->company_id)
                    ->where('brand_id', $brand->id)->exists()) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => __('Brand \':name\' is used by job sheets — it can\'t be deactivated.', ['name' => $brand->name]),
                ], 422));
            }
            $before = $brand->only(array_keys($validated));
            $brand->update($validated);
            RepairAudit::log('brand_updated', $brand, "Brand '{$brand->name}' updated", $before, $brand->only(array_keys($validated)), 'Brand', $brand->name);
        });

        return response()->json(['message' => __('Brand updated.'), 'data' => $brand]);
    }

    public function destroy(RepBrand $brand): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();
        if (RepJobSheet::withoutGlobalScopes()->where('company_id', $brand->company_id)
            ->where('brand_id', $brand->id)->exists()) {
            return response()->json(['message' => "Brand '{$brand->name}' is used by job sheets — it can't be deactivated."], 422);
        }
        DB::transaction(function () use ($brand) {
            $brand->update(['is_active' => false]);
            RepairAudit::log('brand_deactivated', $brand, "Brand '{$brand->name}' deactivated", ['is_active' => true], ['is_active' => false], 'Brand', $brand->name);
        });

        return response()->json(['message' => __('Brand deactivated.')]);
    }

    // ---- Device models (nested under brands) ----

    protected function allModelsExportColumns(): array
    {
        return [
            ['key' => 'name', 'label' => __('Model')],
            ['label' => __('Brand'), 'value' => fn ($row) => $row->brand?->name],
            ['key' => 'job_sheets_count', 'label' => __('Job Sheets')],
            ['label' => __('Status'), 'value' => fn ($row) => $row->is_active ? __('Active') : __('Inactive')],
        ];
    }

    /**
     * Flat model index for the Models tab — the picker flows stay nested
     * (brands/{brand}/models), this one is for management across brands.
     */
    public function allModels(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = RepDeviceModel::query()
            ->leftJoin('rep_brands', 'rep_brands.id', '=', 'rep_device_models.brand_id')
            ->select('rep_device_models.*')
            ->with('brand:id,name')
            ->withCount('jobSheets');

        if ($search = trim((string) $request->get('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('rep_device_models.name', 'like', "%{$search}%")
                    ->orWhere('rep_brands.name', 'like', "%{$search}%");
            });
        }

        if ($brandId = $request->integer('brand_id')) {
            $query->where('rep_device_models.brand_id', $brandId);
        }

        $this->applySort($query, $request, [
            'name' => 'rep_device_models.name',
            'brand' => 'rep_brands.name',
            'job_sheets_count' => 'job_sheets_count',
            'is_active' => 'rep_device_models.is_active',
        ], 'rep_device_models.name', 'asc');

        if ($resp = $this->maybeExport($request, $query, $this->allModelsExportColumns(), 'repair-models', 'Repair Device Models')) {
            return $resp;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 15)));
    }

    public function models(RepBrand $brand): JsonResponse
    {
        return response()->json([
            'data' => $brand->models()->orderBy('name')->get(),
        ]);
    }

    public function storeModel(Request $request, RepBrand $brand): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
        ]);

        $model = DB::transaction(function () use ($brand, $validated) {
            $model = $brand->models()->create(['name' => $validated['name']]);
            RepairAudit::log('device_model_created', $model, "Model '{$model->name}' created under {$brand->name}", null, $model->getAttributes(), 'DeviceModel', $model->name);

            return $model;
        });

        return response()->json(['message' => __('Model created.'), 'data' => $model], 201);
    }

    public function updateModel(Request $request, RepDeviceModel $model): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        DB::transaction(function () use ($model, $validated) {
            if (array_key_exists('is_active', $validated) && ! $validated['is_active'] && $model->is_active
                && RepJobSheet::withoutGlobalScopes()->where('company_id', $model->company_id)
                    ->where('model_id', $model->id)->exists()) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => __('Model \':name\' is used by job sheets — it can\'t be deactivated.', ['name' => $model->name]),
                ], 422));
            }
            $before = $model->only(array_keys($validated));
            $model->update($validated);
            RepairAudit::log('device_model_updated', $model, "Model '{$model->name}' updated", $before, $model->only(array_keys($validated)), 'DeviceModel', $model->name);
        });

        return response()->json(['message' => __('Model updated.'), 'data' => $model]);
    }

    public function destroyModel(RepDeviceModel $model): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();
        if (RepJobSheet::withoutGlobalScopes()->where('company_id', $model->company_id)
            ->where('model_id', $model->id)->exists()) {
            return response()->json(['message' => "Model '{$model->name}' is used by job sheets — it can't be deactivated."], 422);
        }
        DB::transaction(function () use ($model) {
            $model->update(['is_active' => false]);
            RepairAudit::log('device_model_deactivated', $model, "Model '{$model->name}' deactivated", ['is_active' => true], ['is_active' => false], 'DeviceModel', $model->name);
        });

        return response()->json(['message' => __('Model deactivated.')]);
    }
}
