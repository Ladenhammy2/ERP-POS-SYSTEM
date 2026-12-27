<?php

namespace Modules\Assets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Modules\Assets\Models\Asset;
use Modules\Assets\Models\AssetCategory;
use Modules\Assets\Services\AssetService;
use App\Support\TableParams;

class AssetController extends Controller
{
    public function __construct(private AssetService $service) {}

    use ExportsTable;
    use SortsTable;

    protected function indexExportColumns(): array
    {
        return [
            ['key' => 'asset_code', 'label' => __('Code')],
            ['key' => 'name', 'label' => __('Asset')],
            ['key' => 'category.name', 'label' => __('Category')],
            ['key' => 'branch.name', 'label' => __('Branch')],
            ['key' => 'quantity', 'label' => __('Qty')],
            ['key' => 'purchase_price', 'label' => __('Price'), 'format' => 'money'],
            ['key' => 'warranty_expiry_date', 'label' => __('Warranty'), 'format' => 'date'],
            ['key' => 'status', 'label' => __('Status')],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = Asset::with(['category:id,name', 'branch:id,name'])
            ->withSum(['activeAllocations as allocated_qty_sum' => fn ($q) => $q], 'allocated_qty')
            ->leftJoin('ast_categories', 'ast_assets.category_id', '=', 'ast_categories.id')
            ->leftJoin('branches', 'ast_assets.branch_id', '=', 'branches.id')
            ->select('ast_assets.*');

        if ($request->filled('branch_id')) {
            if ($request->input('branch_id') === 'none') {
                \App\Support\BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('ast_assets.branch_id');
            } else {
                \App\Support\BranchScope::assertCanAccess($request->integer('branch_id'));
                $query->where('ast_assets.branch_id', $request->integer('branch_id'));
            }
        }
        if ($request->filled('category_id')) {
            $query->where('ast_assets.category_id', $request->integer('category_id'));
        }
        if ($request->filled('status')) {
            $query->where('ast_assets.status', $request->input('status'));
        }
        if ($request->filled('added_by')) {
            $query->where('ast_assets.created_by', $request->integer('added_by'));
        }
        if ($search = trim((string) $request->input('search'))) {
            $query->where(fn ($q) => $q->where('ast_assets.name', 'like', "%{$search}%")
                ->orWhere('ast_assets.asset_code', 'like', "%{$search}%")
                ->orWhere('ast_assets.serial_number', 'like', "%{$search}%")
                ->orWhere('ast_categories.name', 'like', "%{$search}%")
                ->orWhere('branches.name', 'like', "%{$search}%"));
        }

        $this->applySort($query, $request, [
            'asset_code' => 'ast_assets.asset_code',
            'name' => 'ast_assets.name',
            'category' => 'ast_categories.name',
            'branch' => 'branches.name',
            'qty' => 'ast_assets.quantity',
            'purchase_price' => 'ast_assets.purchase_price',
            'warranty_expiry_date' => 'ast_assets.warranty_expiry_date',
            'status' => 'ast_assets.status',
        ], 'ast_assets.created_at', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->indexExportColumns(), 'assets', 'Assets')) {
            return $resp;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 15)));
    }

    /**
     * Form metadata — categories, branches and assignable users,
     * scoped to the active company.
     */
    public function meta(): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        $user = Auth::user();

        $branches = Branch::where('company_id', $companyId)
            ->where('is_active', true)
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        // Branch-only users only see branches they can access — never
        // key off the raw role code (a stale 'admin' string isn't access).
        if ($user && ! $user->isSuperadmin() && ! $user->hasCompanyAccess($companyId)) {
            $ids = $user->accessibleBranchIds($companyId);
            $branches = $branches->whereIn('id', $ids)->values();
        }

        return response()->json([
            'data' => [
                'categories' => AssetCategory::select('id', 'name')->orderBy('name')->get(),
                'branches' => $branches,
                'users' => User::query()
                    ->where(function ($q) use ($companyId) {
                        $q->whereHas('companies', fn ($cq) => $cq->where('companies.id', $companyId))
                            ->orWhereHas('branches', fn ($bq) => $bq->whereHas('company', fn ($cq2) => $cq2->where('companies.id', $companyId)));
                    })
                    ->select('id', 'name')->orderBy('name')->get(),
                'next_code' => $this->service->generateCode('asset'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'asset_code' => ['nullable', 'string', 'max:100', Rule::unique('ast_assets', 'asset_code')->where('company_id', $companyId)],
            'category_id' => ['required', Rule::exists('ast_categories', 'id')->where('company_id', $companyId)],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('company_id', $companyId)],
            'quantity' => ['required', 'integer', 'min:1'],
            'purchase_date' => ['nullable', 'date'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'model' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'warranty_expiry_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_allocatable' => ['nullable', 'boolean'],
            'image' => ['nullable', 'file'],
        ]);

        // Writable-branch contract: NULL means a company-level (shared)
        // asset — unrestricted members only; a real id must be accessible.
        \App\Support\BranchScope::assertWritable($validated['branch_id'] ?? null);

        $validated['asset_code'] = ($validated['asset_code'] ?? '') ?: $this->service->generateCode('asset');
        $validated['created_by'] = Auth::id();
        $validated['status'] = Asset::STATUS_UNALLOCATED;

        if ($request->hasFile('image')) {
            unset($validated['image']);
        }

        $asset = Asset::create($validated);

        if ($request->hasFile('image')) {
            $asset->update(['image' => \App\Support\SecureUpload::image(
                $request->file('image'), 'product',
                ['dir' => "assets/{$asset->id}", 'field' => 'image', 'company_id' => $asset->company_id]
            )->storage_key]);
        }

        $this->audit('created', "Created asset {$asset->asset_code} — {$asset->name}", $asset->id);

        return response()->json(['message' => __('Asset created.'), 'data' => $asset->load(['category:id,name', 'branch:id,name'])], 201);
    }

    public function update(Request $request, Asset $asset): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['required', Rule::exists('ast_categories', 'id')->where('company_id', $companyId)],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('company_id', $companyId)],
            'quantity' => ['required', 'integer', 'min:1'],
            'purchase_date' => ['nullable', 'date'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'model' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'warranty_expiry_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_allocatable' => ['nullable', 'boolean'],
            'image' => ['nullable', 'file'],
        ]);

        // Gate the row being mutated AND the branch it would move into —
        // a shared (NULL) asset's edit, or a re-branch into a foreign
        // location, is company-level authority.
        \App\Support\BranchScope::assertWritable($asset->branch_id);
        \App\Support\BranchScope::assertWritable($validated['branch_id'] ?? null);

        if ($request->hasFile('image')) {
            if ($asset->image) {
                \App\Support\StorageUsage::release('local', $asset->image, $asset->company_id);
            }
            $validated['image'] = \App\Support\SecureUpload::image(
                $request->file('image'), 'product',
                ['dir' => "assets/{$asset->id}", 'field' => 'image', 'company_id' => $asset->company_id]
            )->storage_key;
        }

        $asset->update($validated);

        $this->audit('updated', "Updated asset {$asset->asset_code} — {$asset->name}", $asset->id);

        return response()->json(['message' => __('Asset updated.'), 'data' => $asset->load(['category:id,name', 'branch:id,name'])]);
    }

    public function destroy(Asset $asset): JsonResponse
    {
        \App\Support\BranchScope::assertWritable($asset->branch_id);

        if ($asset->status !== Asset::STATUS_UNALLOCATED) {
            return response()->json(['message' => __('Only unallocated assets can be deleted. Revoke allocations or complete maintenance first.')], 422);
        }

        if ($asset->image) {
            \App\Support\StorageUsage::release('local', $asset->image, $asset->company_id);
        }

        $this->audit('deleted', "Deleted asset {$asset->asset_code} — {$asset->name}", $asset->id);
        $asset->delete();

        return response()->json(['message' => __('Asset deleted.')]);
    }

    public function image(Asset $asset)
    {
        if (! $asset->image || ! Storage::disk('local')->exists($asset->image)) {
            abort(404);
        }

        // Serve like MediaController: byte-sniffed MIME (images only),
        // nosniff, private cache — response()->file would stamp
        // Cache-Control: public on tenant-bound bytes.
        $absolute = Storage::disk('local')->path($asset->image);
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $absolute) ?: 'application/octet-stream';
        finfo_close($finfo);

        if (! str_starts_with($mime, 'image/')) {
            abort(404);
        }

        return Storage::disk('local')->response($asset->image, null, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="' . basename($asset->image) . '"',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    public function allocate(Request $request, Asset $asset): JsonResponse
    {
        // The allocation is stamped at the asset's branch — gate on it.
        \App\Support\BranchScope::assertWritable($asset->branch_id);

        $validated = $request->validate([
            'receiver_id' => ['required', \App\Support\TenantRule::companyUser()],
            'allocated_qty' => ['required', 'integer', 'min:1'],
            'allocated_date' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $allocation = $this->service->allocate(
                $asset,
                $validated['receiver_id'],
                $validated['allocated_qty'],
                $validated['allocated_date'],
                $validated['reason'] ?? null,
                Auth::id()
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->audit('created', "Allocated asset {$asset->asset_code} ({$allocation->allocation_code})", $asset->id);

        return response()->json(['message' => __('Asset allocated.'), 'data' => $allocation->load('receiver:id,name')], 201);
    }

    public function sendToMaintenance(Request $request, Asset $asset): JsonResponse
    {
        \App\Support\BranchScope::assertWritable($asset->branch_id);

        $validated = $request->validate([
            'assigned_to' => ['nullable', \App\Support\TenantRule::companyUser()],
            'details' => ['nullable', 'string', 'max:2000'],
            'start_date' => ['nullable', 'date'],
        ]);

        try {
            $maintenance = $this->service->sendToMaintenance($asset, $validated, Auth::id());
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->audit('created', "Sent asset {$asset->asset_code} to maintenance ({$maintenance->maintenance_code})", $asset->id);

        return response()->json(['message' => __('Asset sent to maintenance.'), 'data' => $maintenance], 201);
    }

    private function audit(string $action, string $description, ?int $subjectId = null): void
    {
        \App\Models\HRMbot\AuditLog::create([
            'company_id' => session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'assets',
            'action' => $action,
            'subject_type' => 'Asset',
            'subject_id' => $subjectId,
            'description' => $description,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
