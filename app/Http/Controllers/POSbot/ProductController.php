<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Support\NumberSequence;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\OpeningStockItem;
use App\Models\POSbot\StockAdjustmentItem;
use App\Models\POSbot\MasterProductStock;
use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class ProductController extends Controller
{
    use ExportsTable, SortsTable;

    /**
     * List all locations (company + branches) for filtering.
     * 0 = company-level (Head Office), >0 = branch ID.
     */
    public function getLocations(): JsonResponse
    {
        $companyId = session('current_company_id');
        $company = Company::find($companyId, ['id', 'name']);

        // Branch-restricted users only see their permitted locations —
        // "Head Office" (company-level) is an unrestricted-users concept.
        $accessible = \App\Support\BranchScope::accessibleIds();

        $branches = Branch::where('company_id', $companyId)
            ->where('is_active', true)
            ->when(is_array($accessible), fn ($q) => $q->whereIn('id', $accessible))
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(function ($b) {
                return [
                    'id' => $b->id,
                    'name' => $b->name,
                    'code' => $b->code,
                    'type' => 'branch',
                ];
            });

        if ($company && $accessible === null) {
            $branches->prepend([
                'id' => 0,
                'name' => $company->name . ' (Head Office)',
                'code' => 'HO',
                'type' => 'company',
            ]);
        }

        return response()->json(['data' => $branches]);
    }

    public function index(Request $request)
    {
        // ?pos=1 is the POS Terminal's lightweight mode: cards only render
        // name/price/image/stock, so skip eager relations, sort joins and the
        // branch-names hydration the listing page needs.
        $forPos = $request->boolean('pos');

        $query = Product::query()->select('products.*');

        if (!$forPos) {
            $query->with(['category', 'brand', 'unit', 'supplier', 'warrantyPolicy'])
                ->leftJoin('product_categories as product_sort_categories', 'products.category_id', '=', 'product_sort_categories.id')
                ->leftJoin('product_brands as product_sort_brands', 'products.brand_id', '=', 'product_sort_brands.id')
                ->leftJoin('product_units as product_sort_units', 'products.unit_id', '=', 'product_sort_units.id')
                ->leftJoin('suppliers as product_sort_suppliers', 'products.supplier_id', '=', 'product_sort_suppliers.id');
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search, $forPos) {
                $q->where('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('products.barcode', 'like', "%{$search}%")
                    ->when(!$forPos, fn ($qq) => $qq
                        ->orWhere('product_sort_categories.name', 'like', "%{$search}%")
                        ->orWhere('product_sort_brands.name', 'like', "%{$search}%")
                        ->orWhere('product_sort_suppliers.name', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('type')) {
            $query->where('products.type', $request->type);
        }

        if ($request->filled('category_id')) {
            $query->where('products.category_id', $request->category_id);
        }

        if ($request->filled('brand_id')) {
            $query->where('products.brand_id', $request->brand_id);
        }

        if ($request->has('is_active')) {
            $query->where('products.is_active', $request->boolean('is_active'));
        }

        $sortable = [
            'name' => 'products.name',
            'sku' => 'products.sku',
            'barcode' => 'products.barcode',
            'type' => 'products.type',
            'category' => 'product_sort_categories.name',
            'brand' => 'product_sort_brands.name',
            'unit' => 'product_sort_units.name',
            'supplier' => 'product_sort_suppliers.name',
            'cost_price' => 'products.cost_price',
            'selling_price' => 'products.selling_price',
            'wholesale_price' => 'products.wholesale_price',
            'is_active' => 'products.is_active',
            'created_at' => 'products.created_at',
        ];
        if ($forPos) {
            // No relation joins in POS mode — drop the join-based sort keys.
            $sortable = array_diff_key($sortable, array_flip(['category', 'brand', 'unit', 'supplier']));
        }
        $this->applySort($query, $request, $sortable, 'products.name', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->productIndexExportColumns(), 'all-products', 'All Products')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);
        $products = $query->paginate($perPage);

        $this->hydrateIndexStock($products->getCollection(), $request);

        // The comma-joined "Branches" column only exists on the listing page —
        // POS mode skips the extra locations join per product page.
        if (!$forPos) {
            $this->hydrateIndexStockBranchNames($products->getCollection(), session('current_company_id'));
        }

        return response()->json($products);
    }

    private function productIndexExportColumns(): array
    {
        return [
            ['key' => 'name', 'label' => __('Product')],
            ['key' => 'sku', 'label' => 'SKU'],
            ['key' => 'barcode', 'label' => __('Barcode')],
            ['key' => 'type', 'label' => __('Type'), 'value' => fn ($row) => ucfirst((string) $row->type)],
            ['key' => 'category.name', 'label' => __('Category')],
            ['key' => 'brand.name', 'label' => __('Brand')],
            ['key' => 'unit.name', 'label' => __('Unit')],
            ['key' => 'supplier.name', 'label' => __('Supplier')],
            ['key' => 'cost_price', 'label' => __('Cost'), 'format' => 'money'],
            ['key' => 'selling_price', 'label' => __('Retail Price'), 'format' => 'money'],
            ['key' => 'wholesale_price', 'label' => __('Wholesale Price'), 'format' => 'money'],
            ['key' => 'is_active', 'label' => __('Status'), 'value' => fn ($row) => $row->is_active ? 'Active' : 'Inactive'],
            ['key' => 'created_at', 'label' => __('Added On'), 'format' => 'datetime'],
        ];
    }

    private function hydrateIndexStock($products, Request $request): void
    {
        // Resolve stock for the selected location (default: total across all locations)
        // We bypass the branch global scope here because we're manually handling
        // the location filter — the session's branch_id should not interfere.
        $branchIdRaw = $request->get('branch_id');
        $companyId = session('current_company_id');
        $productIds = $products->pluck('id')->toArray();

        if ($branchIdRaw !== null && $branchIdRaw !== '') {
            $locationId = (int) $branchIdRaw;
            // Restricted users may only inspect stock at their own branches —
            // company-level (0) or a foreign branch is rejected.
            if ($locationId === 0) {
                abort_if(BranchScope::accessibleIds() !== null, 403, 'You do not have access to company-level stock');
            } else {
                BranchScope::assertCanAccess($locationId);
            }
            // Load stock for the specified location only
            $stocks = MasterProductStock::withoutGlobalScope('branch')
                ->where('company_id', $companyId)
                ->whereIn('product_id', $productIds)
                ->when($locationId === 0, fn ($q) => $q->whereNull('branch_id'))
                ->when($locationId > 0, fn ($q) => $q->where('branch_id', $locationId))
                ->get()
                ->keyBy('product_id');

            $products->each(function ($product) use ($stocks) {
                $stock = $stocks->get($product->id);
                $product->setRelation('masterProductStock', $stock);
            });
        } else {
            // Default: sum stock across the user's locations (all branches +
            // company-level rows for unrestricted users)
            $accessible = BranchScope::accessibleIds();
            $stocks = MasterProductStock::withoutGlobalScope('branch')
                ->where('company_id', $companyId)
                ->whereIn('product_id', $productIds)
                ->when($accessible !== null, fn ($q) => $q->whereIn('branch_id', $accessible))
                ->selectRaw('product_id, SUM(quantity) as quantity')
                ->groupBy('product_id')
                ->get()
                ->keyBy('product_id');

            $products->each(function ($product) use ($stocks) {
                $stock = $stocks->get($product->id);
                // Create a proper model instance so the relation serializes correctly.
                $model = $stock ? new MasterProductStock(['quantity' => $stock->quantity]) : null;
                $product->setRelation('masterProductStock', $model);
            });
        }

        // Append batches with expiry dates for lot-tracked products (used by POS Terminal expiry warnings).
        // Batches are location-scoped like the stock above — the effective
        // location is the ?branch_id= param when given, else the session branch.
        $lotTrackedIds = $products->filter(fn ($p) => $p->lot_batch_tracking)->pluck('id')->toArray();
        if (!empty($lotTrackedIds)) {
            $batchLocation = ($branchIdRaw !== null && $branchIdRaw !== '')
                ? (int) $branchIdRaw
                : ($request->attributes->get(BranchScope::ALL_BRANCHES_ATTR)
                    ? null // 'all' — the union, not the session's pinned branch
                    : (session('current_branch_id') !== null ? (int) session('current_branch_id') : null));

            $allBatchesQuery = ProductBatch::withoutGlobalScope('branch')
                ->where('company_id', $companyId)
                ->whereIn('product_id', $lotTrackedIds)
                ->where('current_quantity', '>', 0);

            if ($batchLocation !== null) {
                $batchLocation === 0
                    ? $allBatchesQuery->whereNull('branch_id')
                    : $allBatchesQuery->where('branch_id', $batchLocation);
            } elseif (BranchScope::accessibleIds() !== null) {
                $allBatchesQuery->whereIn('branch_id', BranchScope::accessibleIds());
            }

            $allBatches = $allBatchesQuery
                ->get(['id', 'product_id', 'batch_number', 'expiry_date', 'current_quantity'])
                ->groupBy('product_id');
            $products->each(function ($product) use ($allBatches) {
                if ($product->lot_batch_tracking) {
                    $product->setAttribute('batches', ($allBatches->get($product->id) ?? collect())->map(fn ($b) => [
                        'id' => $b->id,
                        'batch_number' => $b->batch_number,
                        'expiry_date' => $b->expiry_date?->format('Y-m-d'),
                        'current_quantity' => (float) $b->current_quantity,
                    ])->values());
                } else {
                    $product->setAttribute('batches', []);
                }
            });
        }
    }

    /**
     * Names of every location where the product holds stock (quantity > 0),
     * comma-joined for the listing's "Branches" column. Company-level stock
     * (NULL branch_id) is labelled with the company name. Skipped in POS mode.
     */
    private function hydrateIndexStockBranchNames($products, $companyId): void
    {
        $productIds = $products->pluck('id')->toArray();
        $accessibleForNames = BranchScope::accessibleIds();
        $stockLocationRows = MasterProductStock::withoutGlobalScope('branch')
            ->leftJoin('branches', 'branches.id', '=', 'master_product_stocks.branch_id')
            ->where('master_product_stocks.company_id', $companyId)
            ->whereIn('master_product_stocks.product_id', $productIds)
            ->where('master_product_stocks.quantity', '>', 0)
            ->when($accessibleForNames !== null, fn ($q) => $q->whereIn('master_product_stocks.branch_id', $accessibleForNames))
            ->orderBy('branches.name')
            ->get(['master_product_stocks.product_id', 'master_product_stocks.branch_id', 'branches.name'])
            ->groupBy('product_id');

        $companyLabel = null;
        if ($stockLocationRows->flatten(1)->contains(fn ($r) => $r->branch_id === null)) {
            $companyLabel = (Company::find($companyId)?->name ?: 'Company') . ' (Head Office)';
        }

        $products->each(function ($product) use ($stockLocationRows, $companyLabel) {
            $names = ($stockLocationRows->get($product->id) ?? collect())
                ->map(fn ($r) => $r->branch_id === null ? $companyLabel : $r->name)
                ->filter()
                ->unique()
                ->values();
            $product->setAttribute('stock_branch_names', $names->implode(', '));
        });
    }

    /**
     * Lightweight search endpoint optimized for cart autocomplete/select dropdowns.
     * Returns only the fields needed for display — no relations, no stock data.
     */
    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        $query = Product::query()->where('is_active', true);

        if ($search !== '') {
            if (DB::getDriverName() !== 'sqlite') {
                $query->where(function ($q) use ($search) {
                    $q->whereFullText(['name', 'sku', 'barcode'], $search)
                      ->orWhere('name', 'like', "%{$search}%")
                      ->orWhere('sku', 'like', "%{$search}%")
                      ->orWhere('barcode', 'like', "%{$search}%");
                });
            } else {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('sku', 'like', "%{$search}%")
                      ->orWhere('barcode', 'like', "%{$search}%");
                });
            }
        }

        $products = $query
            ->with('taxRate.subTaxes:id,rate,is_active')
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name', 'sku', 'barcode', 'selling_price', 'cost_price', 'type', 'track_stock', 'unit_id', 'tax_rate_id', 'tax_type']);

        // Resolved tax rate travels with the payload so cart UIs can preview
        // totals; the server still re-derives it authoritatively at save.
        $products->transform(fn ($p) => tap($p, fn ($m) => $m->tax_rate = \App\Support\TaxResolver::forItem($m)['rate']));

        return response()->json(['data' => $products]);
    }

    public function nextSku(): JsonResponse
    {
        return response()->json(['data' => ['sku' => $this->peekSku()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:64'],
            'barcode' => ['nullable', 'string', 'max:64'],
            'barcode_type' => ['nullable', 'string', 'in:CODE128,EAN13,UPCA,CODE39'],
            'type' => ['nullable', 'in:physical,service,assembly,digital'],
            'category_id' => ['nullable', \App\Support\TenantRule::exists('product_categories')],
            'brand_id' => ['nullable', \App\Support\TenantRule::exists('product_brands')],
            'description' => ['nullable', 'string', 'max:5000'],
            // Product images are file uploads only — a remote-URL field
            // used to be accepted here (SSRF/hotlink surface); the column
            // is written exclusively by image_file through SecureUpload.
            'image_file' => ['nullable', 'file'],
            'cost_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'retail_profit_percent' => ['nullable', 'numeric', 'min:0', 'max:99999.9999'],
            'selling_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'wholesale_profit_percent' => ['nullable', 'numeric', 'min:0', 'max:99999.9999'],
            'wholesale_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'tax_class' => ['nullable', 'in:standard,zero_rated,exempt'],
            'tax_inclusive' => ['nullable', 'boolean'],
            'tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
            'tax_type' => ['nullable', 'in:inclusive,exclusive'],
            'wholesale_tiers' => ['nullable', 'array', 'max:20'],
            'wholesale_tiers.*' => ['array', 'max:10'],
            'track_stock' => ['nullable', 'boolean'],
            'reorder_level' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'reorder_quantity' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'unit_id' => ['nullable', \App\Support\TenantRule::exists('product_units')],
            'lot_batch_tracking' => ['nullable', 'boolean'],
            'expiry_tracking' => ['nullable', 'boolean'],
            'serial_tracking' => ['nullable', 'boolean'],
            'has_variants' => ['nullable', 'boolean'],
            'variant_data' => ['nullable', 'array', 'max:100'],
            'variant_data.*.sku' => ['nullable', 'string', 'max:64'],
            'variant_data.*.barcode' => ['nullable', 'string', 'max:64'],
            'variant_data.*.attributes' => ['nullable', 'array', 'max:20'],
            'variant_data.*.attributes.*' => ['array', 'max:10'],
            'variant_data.*.cost_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'variant_data.*.retail_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'variant_data.*.wholesale_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'modifiers' => ['nullable', 'array', 'max:50'],
            'modifiers.*' => ['array', 'max:15'],
            'sellable_pos' => ['nullable', 'boolean'],
            'sellable_online' => ['nullable', 'boolean'],
            'fast_key' => ['nullable', 'boolean'],
            'age_restriction' => ['nullable', 'in:none,18_plus,21_plus,prescription'],
            'supplier_id' => ['nullable', \App\Support\TenantRule::existsForBranch('suppliers')],
            'supplier_product_code' => ['nullable', 'string', 'max:255'],
            'warranty_policy_id' => ['nullable', \App\Support\TenantRule::existsForBranch('warranty_policies')],
            'is_active' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        if ($request->hasFile('image_file')) {
            // Host-agnostic path — the model accessor re-roots it to the
            // requesting host so localhost/LAN/mobile clients all resolve it.
            $validated['image'] = \App\Support\SecureUpload::image(
                $request->file('image_file'), 'product',
                ['dir' => 'product-images', 'field' => 'image_file', 'company_id' => (int) session('current_company_id')]
            )->storage_key;
        }
        unset($validated['image_file']);

        // Catalog ownership: submitted branch wins ('0' = company-level,
        // unrestricted-gated), else the session pin. A restricted user who
        // resolves NULL would mint company-level config — gate it.
        $branchId = BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );
        if ($branchId === null) {
            BranchScope::assertCanViewCompanyLevel();
        }

        // tax_type is canonical; keep the legacy tax_inclusive flag in sync so
        // older consumers never see the two fields disagree.
        if (array_key_exists('tax_type', $validated)) {
            $validated['tax_inclusive'] = $validated['tax_type'] === 'inclusive';
        } elseif (array_key_exists('tax_inclusive', $validated)) {
            $validated['tax_type'] = !empty($validated['tax_inclusive']) ? 'inclusive' : 'exclusive';
        }

        // Barcodes must be unique per company — a duplicate lets one
        // product's scan ring up another (price substitution).
        if (! empty($validated['barcode'])
            && Product::where('barcode', $validated['barcode'])->exists()) {
            return response()->json([
                'message' => __('The barcode has already been taken.'),
                'errors' => ['barcode' => ['The barcode has already been taken.']],
            ], 422);
        }

        // Friendly 422 for the company-scoped unique index on sku —
        // without this a collision surfaces as an unhandled 500.
        if (! empty($validated['sku'])
            && Product::where('sku', $validated['sku'])->exists()) {
            return response()->json([
                'message' => __('The sku has already been taken.'),
                'errors' => ['sku' => ['The sku has already been taken.']],
            ], 422);
        }

        $sku = $validated['sku'] ?? $this->generateSku();

        // The (company_id, barcode_live) and (company_id, sku) unique
        // indexes are the final guard — the pre-checks above can lose a
        // race with a concurrent create; translate the collision into
        // the same friendly 422 instead of a raw 500.
        try {
            $product = DB::transaction(function () use ($validated, $sku, $branchId) {
                $product = Product::create(array_merge($validated, [
                    'sku' => $sku,
                    'branch_id' => $branchId,
                ]));

                $this->logAudit('created', $product, null, $product->getAttributes());

                return $product;
            });
        } catch (QueryException $e) {
            return $this->uniqueConflictResponse($e);
        }

        return response()->json([
            'message' => __('Product created successfully'),
            'data' => $product->load(['category', 'brand', 'unit', 'supplier', 'warrantyPolicy', 'masterProductStock']),
        ], 201);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json(['data' => $product->load(['category', 'brand', 'unit', 'supplier', 'warrantyPolicy', 'masterProductStock', 'taxRate'])]);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        // NULL-branch products are shared company-level config.
        BranchScope::assertWritable($product->branch_id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:64'],
            'barcode' => ['nullable', 'string', 'max:64'],
            'barcode_type' => ['nullable', 'string', 'in:CODE128,EAN13,UPCA,CODE39'],
            'type' => ['nullable', 'in:physical,service,assembly,digital'],
            'category_id' => ['nullable', \App\Support\TenantRule::exists('product_categories')],
            'brand_id' => ['nullable', \App\Support\TenantRule::exists('product_brands')],
            'description' => ['nullable', 'string', 'max:5000'],
            // Product images are file uploads only — a remote-URL field
            // used to be accepted here (SSRF/hotlink surface); the column
            // is written exclusively by image_file through SecureUpload.
            'image_file' => ['nullable', 'file'],
            'cost_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'retail_profit_percent' => ['nullable', 'numeric', 'min:0', 'max:99999.9999'],
            'selling_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'wholesale_profit_percent' => ['nullable', 'numeric', 'min:0', 'max:99999.9999'],
            'wholesale_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'tax_class' => ['nullable', 'in:standard,zero_rated,exempt'],
            'tax_inclusive' => ['nullable', 'boolean'],
            'tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
            'tax_type' => ['nullable', 'in:inclusive,exclusive'],
            'wholesale_tiers' => ['nullable', 'array', 'max:20'],
            'wholesale_tiers.*' => ['array', 'max:10'],
            'track_stock' => ['nullable', 'boolean'],
            'reorder_level' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'reorder_quantity' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'unit_id' => ['nullable', \App\Support\TenantRule::exists('product_units')],
            'lot_batch_tracking' => ['nullable', 'boolean'],
            'expiry_tracking' => ['nullable', 'boolean'],
            'serial_tracking' => ['nullable', 'boolean'],
            'has_variants' => ['nullable', 'boolean'],
            'variant_data' => ['nullable', 'array', 'max:100'],
            'variant_data.*.sku' => ['nullable', 'string', 'max:64'],
            'variant_data.*.barcode' => ['nullable', 'string', 'max:64'],
            'variant_data.*.attributes' => ['nullable', 'array', 'max:20'],
            'variant_data.*.attributes.*' => ['array', 'max:10'],
            'variant_data.*.cost_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'variant_data.*.retail_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'variant_data.*.wholesale_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'modifiers' => ['nullable', 'array', 'max:50'],
            'modifiers.*' => ['array', 'max:15'],
            'sellable_pos' => ['nullable', 'boolean'],
            'sellable_online' => ['nullable', 'boolean'],
            'fast_key' => ['nullable', 'boolean'],
            'age_restriction' => ['nullable', 'in:none,18_plus,21_plus,prescription'],
            'supplier_id' => ['nullable', \App\Support\TenantRule::existsForBranch('suppliers')],
            'supplier_product_code' => ['nullable', 'string', 'max:255'],
            'warranty_policy_id' => ['nullable', \App\Support\TenantRule::existsForBranch('warranty_policies')],
            'is_active' => ['nullable', 'boolean'],
            // Explicit flag replacing the old remote-URL field's "clear on
            // empty string" semantics — an upload always wins over it.
            'remove_image' => ['nullable', 'boolean'],
        ]);

        if ($request->hasFile('image_file')) {
            $validated['image'] = \App\Support\SecureUpload::image(
                $request->file('image_file'), 'product',
                ['dir' => 'product-images', 'field' => 'image_file', 'company_id' => $product->company_id]
            )->storage_key;
        } elseif ($request->boolean('remove_image')) {
            $validated['image'] = null;
        }
        unset($validated['image_file'], $validated['remove_image']);

        // Barcode uniqueness on update too — ignore self.
        if (!empty($validated['barcode'])) {
            $dupe = Product::where('barcode', $validated['barcode'])
                ->whereKeyNot($product->id)
                ->exists();
            if ($dupe) {
                return response()->json([
                    'message' => __('The barcode has already been taken.'),
                    'errors' => ['barcode' => ['The barcode has already been taken.']],
                ], 422);
            }
        }

        // Friendly 422 for the company-scoped unique index on sku.
        if (!empty($validated['sku'])
            && Product::where('sku', $validated['sku'])->whereKeyNot($product->id)->exists()) {
            return response()->json([
                'message' => __('The sku has already been taken.'),
                'errors' => ['sku' => ['The sku has already been taken.']],
            ], 422);
        }

        // tax_type is canonical; keep the legacy tax_inclusive flag in sync so
        // older consumers never see the two fields disagree.
        if (array_key_exists('tax_type', $validated)) {
            $validated['tax_inclusive'] = $validated['tax_type'] === 'inclusive';
        } elseif (array_key_exists('tax_inclusive', $validated)) {
            $validated['tax_type'] = !empty($validated['tax_inclusive']) ? 'inclusive' : 'exclusive';
        }

        $oldValues = $product->getAttributes();

        try {
            DB::transaction(function () use ($product, $validated, $oldValues) {
                $product->update($validated);

                $this->logAudit('updated', $product, $oldValues, $product->fresh()->getAttributes());
            });
        } catch (QueryException $e) {
            return $this->uniqueConflictResponse($e);
        }

        // An image that was replaced or cleared frees its file — but only
        // when it lives under this app's product-images dir (never an
        // external URL, never another tenant's path). Compare raw attributes —
        // the accessor re-roots to the current host and would always differ.
        $freshRaw = $product->fresh()->getAttributes();
        if (($oldValues['image'] ?? null) && $oldValues['image'] !== ($freshRaw['image'] ?? null)) {
            $this->deleteProductImageFile($oldValues['image'], $product->company_id);
        }

        return response()->json([
            'message' => __('Product updated successfully'),
            'data' => $product->fresh()->load(['category', 'brand', 'unit', 'supplier', 'warrantyPolicy', 'masterProductStock']),
        ]);
    }

    public function destroy(Product $product): JsonResponse
    {
        BranchScope::assertWritable($product->branch_id);

        // Check if the product has any stock records with stock in them
        $hasSaleItems = SaleItem::where('product_id', $product->id)->exists();
        $hasPurchaseItems = PurchaseOrderItem::where('product_id', $product->id)->where('received_qty', '>', 0)->exists();
        $hasOpeningStock = OpeningStockItem::where('product_id', $product->id)->where('quantity', '>', 0)->exists();
        $hasStockAdjustments = StockAdjustmentItem::where('product_id', $product->id)->exists();
        $hasCurrentStock = MasterProductStock::where('product_id', $product->id)->where('quantity', '>', 0)->exists();

        if ($hasSaleItems || $hasPurchaseItems || $hasOpeningStock || $hasStockAdjustments || $hasCurrentStock) {
            return response()->json([
                'message' => __('Cannot delete item, it has stock record data.'),
            ], 422);
        }

        $oldValues = $product->getAttributes();
        $name = $product->name;

        DB::transaction(function () use ($product, $oldValues, $name) {
            $product->delete();

            $this->logAudit('deleted', null, $oldValues, null, $name);
        });

        return response()->json(['message' => __('Product deleted successfully')]);
    }

    /**
     * Translate a unique-index collision into the same 422 the duplicate
     * pre-checks return. The index name inside the exception identifies
     * the field; anything we don't recognise is rethrown untouched so
     * unrelated DB failures still surface as real errors.
     */
    private function uniqueConflictResponse(QueryException $e): JsonResponse
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;
        $isIntegrityViolation = $sqlState === '23000' || $driverCode === 1062 || $driverCode === 19;

        $field = str_contains($e->getMessage(), 'barcode_live') ? 'barcode'
            : (str_contains($e->getMessage(), 'sku') ? 'sku' : null);

        if (! $isIntegrityViolation || $field === null) {
            throw $e;
        }

        return response()->json([
            'message' => __('The :p1 has already been taken.', ['p1' => $field]),
            'errors' => [$field => ["The {$field} has already been taken."]],
        ], 422);
    }

    /**
     * Unlink a stored product image — only when the value points at a file
     * under this install's product-images dir (the model helper accepts
     * both the portable key and legacy any-host URLs; basename + a strict
     * filename whitelist make traversal impossible). Removes the private
     * copy plus any pre-migration public leftover. External URLs are
     * ignored.
     */
    private function deleteProductImageFile(?string $image, ?int $companyId = null): void
    {
        $filename = Product::localImageFilename($image);
        if ($filename !== null) {
            \App\Support\StorageUsage::release('local', 'product-images/' . $filename, $companyId);
            if (is_file(public_path('product-images/' . $filename))) {
                @unlink(public_path('product-images/' . $filename));
            }
        }
    }

    private function generateSku(): string
    {
        $companyId = session('current_company_id');
        $next = NumberSequence::nextForColumn(
            "posbot.product.sku:{$companyId}",
            (new Product)->getTable(),
            'sku',
            'PRD-',
            ['company_id' => $companyId]
        );

        return 'PRD-' . str_pad($next, 4, '0', STR_PAD_LEFT);
    }

    private function peekSku(): string
    {
        $companyId = session('current_company_id');
        $next = NumberSequence::peekForColumn(
            "posbot.product.sku:{$companyId}",
            (new Product)->getTable(),
            'sku',
            'PRD-',
            ['company_id' => $companyId]
        );

        return 'PRD-' . str_pad($next, 4, '0', STR_PAD_LEFT);
    }

    private function logAudit(string $action, ?Product $product, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $product?->company_id ?? session('current_company_id'),
            'branch_id' => session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'product',
            'action' => $action,
            'subject_type' => 'Product',
            'subject_id' => $product?->id,
            'subject_name' => $subjectName ?? ($product?->name ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $product?->name),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown product';

        return match ($action) {
            'created' => "Created product \"{$name}\"",
            'updated' => "Updated product \"{$name}\"",
            'deleted' => "Deleted product \"{$name}\"",
            default => "{$action} product \"{$name}\"",
        };
    }
}
