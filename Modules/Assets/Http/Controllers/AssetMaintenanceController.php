<?php

namespace Modules\Assets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Modules\Assets\Models\AssetMaintenance;
use Modules\Assets\Services\AssetService;
use App\Support\TableParams;

class AssetMaintenanceController extends Controller
{
    public function __construct(private AssetService $service) {}

    use ExportsTable;
    use SortsTable;

    protected function indexExportColumns(): array
    {
        return [
            ['key' => 'maintenance_code', 'label' => __('Code')],
            ['key' => 'asset.name', 'label' => __('Asset')],
            ['key' => 'asset.asset_code', 'label' => __('Asset Code')],
            ['key' => 'assignee.name', 'label' => __('Assigned To')],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'cost', 'label' => __('Cost'), 'format' => 'money'],
            ['key' => 'start_date', 'label' => __('Started'), 'format' => 'date'],
            ['key' => 'completion_date', 'label' => __('Completed'), 'format' => 'date'],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = AssetMaintenance::with(['asset:id,asset_code,name', 'assignee:id,name', 'branch:id,name'])
            ->leftJoin('ast_assets', 'ast_maintenances.asset_id', '=', 'ast_assets.id')
            ->leftJoin('users as assignees', 'ast_maintenances.assigned_to', '=', 'assignees.id')
            ->leftJoin('branches', 'ast_maintenances.branch_id', '=', 'branches.id')
            ->select('ast_maintenances.*');

        if ($request->filled('status')) {
            $query->where('ast_maintenances.status', $request->input('status'));
        }
        if ($request->filled('branch_id')) {
            \App\Support\BranchScope::assertCanAccess($request->integer('branch_id'));
            $query->where('ast_maintenances.branch_id', $request->integer('branch_id'));
        }
        if ($request->filled('assigned_to')) {
            $query->where('ast_maintenances.assigned_to', $request->integer('assigned_to'));
        }
        if ($request->filled('added_by')) {
            $query->where('ast_maintenances.created_by', $request->integer('added_by'));
        }
        if ($search = trim((string) $request->input('search'))) {
            $query->where(fn ($q) => $q->where('ast_maintenances.maintenance_code', 'like', "%{$search}%")
                ->orWhere('ast_assets.name', 'like', "%{$search}%")
                ->orWhere('ast_assets.asset_code', 'like', "%{$search}%")
                ->orWhere('assignees.name', 'like', "%{$search}%"));
        }

        $this->applySort($query, $request, [
            'maintenance_code' => 'ast_maintenances.maintenance_code',
            'asset' => 'ast_assets.name',
            'assignee' => 'assignees.name',
            'status' => 'ast_maintenances.status',
            'cost' => 'ast_maintenances.cost',
            'start_date' => 'ast_maintenances.start_date',
            'completion_date' => 'ast_maintenances.completion_date',
        ], 'ast_maintenances.created_at', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->indexExportColumns(), 'asset-maintenance', 'Asset Maintenance')) {
            return $resp;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 15)));
    }

    /**
     * Field-split update — the sender edits send details, the assignee (or
     * a user holding asset.maintenance) edits completion fields. Setting
     * status=completed returns the asset to unallocated.
     */
    public function update(Request $request, AssetMaintenance $maintenance): JsonResponse
    {
        \App\Support\BranchScope::assertWritable($maintenance->branch_id);

        $user = Auth::user();
        $isReceiver = $user->id === $maintenance->assigned_to || $user->hasPermission('asset.maintenance');
        $scope = $isReceiver ? 'receiver' : 'sender';

        $validated = $request->validate([
            'assigned_to' => ['nullable', \App\Support\TenantRule::companyUser()],
            'details' => ['nullable', 'string', 'max:2000'],
            'maintenance_note' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', Rule::in(['pending', 'in_progress', 'completed'])],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'start_date' => ['nullable', 'date'],
            'completion_date' => ['nullable', 'date'],
            'attachment' => ['nullable', 'file'],
        ]);

        if ($request->hasFile('attachment')) {
            if ($maintenance->attachment) {
                \App\Support\StorageUsage::release('local', $maintenance->attachment, $maintenance->company_id);
            }
            $validated['attachment'] = \App\Support\SecureUpload::handle(
                $request->file('attachment'), 'attachment',
                ['dir' => "assets/maintenance/{$maintenance->id}", 'field' => 'attachment', 'company_id' => $maintenance->company_id]
            )->storage_key;
        }

        $maintenance = $this->service->updateMaintenance($maintenance, $validated, $scope);

        return response()->json(['message' => __('Maintenance updated.'), 'data' => $maintenance->load('assignee:id,name')]);
    }

    public function complete(AssetMaintenance $maintenance): JsonResponse
    {
        \App\Support\BranchScope::assertWritable($maintenance->branch_id);

        $maintenance = $this->service->completeMaintenance($maintenance);

        return response()->json(['message' => __('Maintenance completed — asset is unallocated again.'), 'data' => $maintenance]);
    }

    public function attachment(AssetMaintenance $maintenance)
    {
        if (! $maintenance->attachment || ! Storage::disk('local')->exists($maintenance->attachment)) {
            abort(404);
        }

        return response()->download(
            Storage::disk('local')->path($maintenance->attachment),
            $maintenance->maintenance_code.'-'.basename($maintenance->attachment),
            ['X-Content-Type-Options' => 'nosniff']
        );
    }
}
