<?php

namespace Modules\Assets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Assets\Models\AssetAllocation;
use Modules\Assets\Services\AssetService;
use App\Support\TableParams;

class AssetAllocationController extends Controller
{
    public function __construct(private AssetService $service) {}

    use ExportsTable;
    use SortsTable;

    protected function indexExportColumns(): array
    {
        return [
            ['key' => 'allocation_code', 'label' => __('Code')],
            ['key' => 'asset.name', 'label' => __('Asset')],
            ['key' => 'asset.asset_code', 'label' => __('Asset Code')],
            ['key' => 'receiver.name', 'label' => __('Assigned To')],
            ['key' => 'allocated_qty', 'label' => __('Qty')],
            ['key' => 'allocated_date', 'label' => __('Allocated On'), 'format' => 'date'],
            ['key' => 'branch.name', 'label' => __('Branch')],
            ['key' => 'reason', 'label' => __('Reason')],
        ];
    }

    protected function revokedExportColumns(): array
    {
        return [
            ['key' => 'revoke_code', 'label' => __('Revocation Code')],
            ['key' => 'allocation_code', 'label' => __('Allocation')],
            ['key' => 'asset.name', 'label' => __('Asset')],
            ['key' => 'receiver.name', 'label' => __('Returned By')],
            ['key' => 'allocated_qty', 'label' => __('Qty')],
            ['key' => 'revoked_date', 'label' => __('Returned On'), 'format' => 'date'],
            ['key' => 'revokedBy.name', 'label' => __('Revoked By')],
            ['key' => 'revoke_reason', 'label' => __('Reason / Condition')],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = AssetAllocation::with(['asset:id,asset_code,name', 'receiver:id,name', 'branch:id,name'])
            ->leftJoin('ast_assets', 'ast_allocations.asset_id', '=', 'ast_assets.id')
            ->leftJoin('users as receivers', 'ast_allocations.receiver_id', '=', 'receivers.id')
            ->leftJoin('branches', 'ast_allocations.branch_id', '=', 'branches.id')
            ->select('ast_allocations.*')
            ->where('ast_allocations.status', 'active');

        if ($request->filled('branch_id')) {
            \App\Support\BranchScope::assertCanAccess($request->integer('branch_id'));
            $query->where('ast_allocations.branch_id', $request->integer('branch_id'));
        }
        if ($request->filled('receiver_id')) {
            $query->where('ast_allocations.receiver_id', $request->integer('receiver_id'));
        }
        if ($request->filled('added_by')) {
            $query->where('ast_allocations.created_by', $request->integer('added_by'));
        }
        if ($search = trim((string) $request->input('search'))) {
            $query->where(fn ($q) => $q->where('ast_allocations.allocation_code', 'like', "%{$search}%")
                ->orWhere('ast_assets.name', 'like', "%{$search}%")
                ->orWhere('ast_assets.asset_code', 'like', "%{$search}%")
                ->orWhere('receivers.name', 'like', "%{$search}%"));
        }

        $this->applySort($query, $request, [
            'allocation_code' => 'ast_allocations.allocation_code',
            'asset' => 'ast_assets.name',
            'receiver' => 'receivers.name',
            'allocated_qty' => 'ast_allocations.allocated_qty',
            'allocated_date' => 'ast_allocations.allocated_date',
            'branch' => 'branches.name',
            'reason' => 'ast_allocations.reason',
        ], 'ast_allocations.created_at', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->indexExportColumns(), 'asset-allocations', 'Allocated Assets')) {
            return $resp;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 15)));
    }

    public function revoked(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = AssetAllocation::with(['asset:id,asset_code,name', 'receiver:id,name', 'revokedBy:id,name', 'branch:id,name'])
            ->leftJoin('ast_assets', 'ast_allocations.asset_id', '=', 'ast_assets.id')
            ->leftJoin('users as receivers', 'ast_allocations.receiver_id', '=', 'receivers.id')
            ->leftJoin('users as revokers', 'ast_allocations.revoked_by', '=', 'revokers.id')
            ->leftJoin('branches', 'ast_allocations.branch_id', '=', 'branches.id')
            ->select('ast_allocations.*')
            ->where('ast_allocations.status', 'revoked');

        if ($request->filled('branch_id')) {
            \App\Support\BranchScope::assertCanAccess($request->integer('branch_id'));
            $query->where('ast_allocations.branch_id', $request->integer('branch_id'));
        }
        if ($request->filled('receiver_id')) {
            $query->where('ast_allocations.receiver_id', $request->integer('receiver_id'));
        }
        if ($request->filled('revoked_by')) {
            $query->where('ast_allocations.revoked_by', $request->integer('revoked_by'));
        }
        if ($request->filled('added_by')) {
            $query->where('ast_allocations.created_by', $request->integer('added_by'));
        }
        if ($search = trim((string) $request->input('search'))) {
            $query->where(fn ($q) => $q->where('ast_allocations.allocation_code', 'like', "%{$search}%")
                ->orWhere('ast_allocations.revoke_code', 'like', "%{$search}%")
                ->orWhere('ast_assets.name', 'like', "%{$search}%")
                ->orWhere('ast_assets.asset_code', 'like', "%{$search}%")
                ->orWhere('receivers.name', 'like', "%{$search}%"));
        }

        $this->applySort($query, $request, [
            'revoke_code' => 'ast_allocations.revoke_code',
            'allocation_code' => 'ast_allocations.allocation_code',
            'asset' => 'ast_assets.name',
            'receiver' => 'receivers.name',
            'allocated_qty' => 'ast_allocations.allocated_qty',
            'revoked_date' => 'ast_allocations.revoked_date',
            'revoked_by' => 'revokers.name',
            'revoke_reason' => 'ast_allocations.revoke_reason',
        ], 'ast_allocations.revoked_date', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->revokedExportColumns(), 'asset-revocations', 'Revoked Assets')) {
            return $resp;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 15)));
    }

    public function revoke(Request $request, AssetAllocation $allocation): JsonResponse
    {
        // Revoking returns stock to the asset's pool — gate on the
        // allocation's branch (NULL = company-level → unrestricted only).
        \App\Support\BranchScope::assertWritable($allocation->branch_id);

        $validated = $request->validate([
            'revoked_date' => ['required', 'date'],
            'revoke_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $this->service->revoke(
                $allocation,
                $validated['revoke_reason'] ?? null,
                $validated['revoked_date'],
                Auth::id()
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        \App\Models\HRMbot\AuditLog::create([
            'company_id' => session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'assets',
            'action' => 'updated',
            'subject_type' => 'AssetAllocation',
            'subject_id' => $allocation->id,
            'description' => "Revoked allocation {$allocation->allocation_code} ({$allocation->revoke_code})",
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return response()->json(['message' => __('Allocation revoked.'), 'data' => $allocation->refresh()]);
    }
}
