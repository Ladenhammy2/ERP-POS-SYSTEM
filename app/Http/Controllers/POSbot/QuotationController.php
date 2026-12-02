<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Quotation;
use App\Models\POSbot\QuotationItem;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\StockMovement;
use App\Models\HRMbot\AuditLog;
use App\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;
use App\Support\BatchExpiryPolicy;
use App\Support\Idempotent;

class QuotationController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function quotationExportColumns(): array
    {
        return [
            ['key' => 'quote_number', 'label' => __('Quote Number')],
            ['key' => 'quote_date', 'label' => __('Quote Date'), 'format' => 'date'],
            ['key' => 'valid_until', 'label' => __('Valid Until'), 'format' => 'date'],
            ['key' => 'customer.name', 'label' => __('Customer')],
            ['key' => 'branch.name', 'label' => __('Branch'), 'value' => fn ($row) => $row->branch->name ?? 'Company-level'],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'grand_total', 'label' => __('Grand Total'), 'format' => 'money'],
            ['key' => 'creator.name', 'label' => __('Added By')],
            ['key' => 'created_at', 'label' => __('Added On'), 'format' => 'datetime'],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = Quotation::query()
            ->with(['customer:id,name,code,phone', 'creator:id,name', 'salesPerson:id,name', 'branch:id,name,code', 'items:id,quotation_id,product_id,quantity,line_total']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('branch_id')) {
            $branchId = (int) $request->branch_id;
            if ($branchId === 0) {
                \App\Support\BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('branch_id');
            } else {
                \App\Support\BranchScope::assertCanAccess($branchId);
                $query->where('branch_id', $branchId);
            }
        }

        if ($request->filled('added_by')) {
            $query->where('created_by', $request->added_by);
        }

        if ($request->filled('date_from')) {
            $query->where('quote_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('quote_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('quote_number', 'like', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                  });
            });
        }

        $this->applySort($query, $request, [
            'quote_number' => 'quotations.quote_number',
            'quote_date' => 'quotations.quote_date',
            'valid_until' => 'quotations.valid_until',
            'grand_total' => 'quotations.grand_total',
            'status' => 'quotations.status',
            'created_at' => 'quotations.created_at',
        ]);

        if ($resp = $this->maybeExport($request, $query, $this->quotationExportColumns(), 'quotations', 'Quotations')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 50);
        $quotations = $query->paginate($perPage);

        return response()->json($quotations);
    }

    public function nextQuoteNo(): JsonResponse
    {
        return response()->json([
            'data' => ['quote_number' => Quotation::peekQuoteNo()],
        ]);
    }

    public function searchProducts(Request $request): JsonResponse
    {
        $search = trim($request->get('search') ?? $request->get('q') ?? '');
        // ?product_ids=1,2,3 fetches known products by id — used to refresh
        // row stock when the form's branch changes after products were added.
        $productIds = collect(explode(',', (string) $request->input('product_ids', '')))
            ->map(fn ($v) => (int) trim($v))->filter(fn ($v) => $v > 0)->unique()->values();
        if ($search === '' && $productIds->isEmpty()) {
            return response()->json(['data' => []]);
        }
        // An explicit ?branch_id (0 = Head Office) reflects the branch picked
        // on the create/edit form; absent → session working location.
        $branchId = $request->filled('branch_id')
            ? \App\Support\BranchScope::writableBranchId($request)
            : session('current_branch_id');

        // Quotations bypass stock validation — all products are selectable
        $products = Product::query()
            ->when($productIds->isNotEmpty(), fn ($q) => $q->whereIn('id', $productIds))
            ->when($productIds->isEmpty(), fn ($q) => $q->where(function ($sq) use ($search) {
                $sq->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%")
                  ->orWhere('barcode', 'like', "%{$search}%");
            }))
            ->limit(50)
            ->get(['id', 'name', 'sku', 'barcode', 'selling_price', 'cost_price', 'tax_class', 'tax_inclusive', 'track_stock', 'lot_batch_tracking']);

        // Cost/margin data is catalog-level information — this endpoint only
        // requires quotations.create, so cashiers must not see it.
        $canSeeCost = (bool) $request->user()?->hasPermission('products.view');

        $result = $products->map(function ($product) use ($branchId, $canSeeCost) {
            $masterStock = MasterProductStock::getOrCreateForProduct($product->id, $branchId);
            $availableQty = (float) $masterStock->available_quantity;

            return [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'selling_price' => (float) $product->selling_price,
                'cost_price' => $canSeeCost ? (float) $product->cost_price : null,
                'tax_class' => $product->tax_class,
                'tax_inclusive' => (bool) $product->tax_inclusive,
                'track_stock' => (bool) $product->track_stock,
                'lot_batch_tracking' => (bool) $product->lot_batch_tracking,
                'available_qty' => $availableQty,
                'out_of_stock' => $product->track_stock && $availableQty <= 0,
            ];
        });

        return response()->json(['data' => $result]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($existing = Idempotent::existing(Quotation::class, $request)) {
            return $this->storeResponse($existing, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'customer_id' => ['nullable', \App\Support\TenantRule::existsForBranch('customers')],
            'sales_person_id' => ['nullable', \App\Support\TenantRule::companyUser()],
            'quote_date' => ['required', 'date'],
            'valid_until' => ['required', 'date', 'after_or_equal:quote_date'],
            'status' => ['nullable', 'in:DRAFT,SENT'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'invoice_discount_type' => ['nullable', 'in:NONE,FIXED,PERCENTAGE'],
            'invoice_discount_value' => ['nullable', 'numeric', 'min:0'],
            'order_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['required', 'in:NONE,FIXED,PERCENTAGE'],
            'items.*.discount_value' => ['required', 'numeric', 'min:0'],
            // tax_rate is a legacy client field — accepted for compat but
            // never trusted; the applied rate is resolved from tax_rates.
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
        ]);

        // Inactive products are hidden from pickers but remain valid
        // exists targets — a crafted request could quote discontinued
        // stock.
        \App\Support\TenantRule::assertActive('products', array_column($validated['items'], 'product_id'));

        $invoiceDiscountType = $validated['invoice_discount_type'] ?? 'NONE';
        $invoiceDiscountValue = (float) ($validated['invoice_discount_value'] ?? 0);
        $orderTaxRate = (float) ($validated['order_tax_rate'] ?? 0);

        // Prices are customer-facing even on a quote — the catalog floor
        // and discount cap apply before the document is ever stored.
        \App\Support\PricingPolicy::assert($validated['items'], 'retail', null, Auth::user(),
            ['invoice_discount_type' => $invoiceDiscountType, 'invoice_discount_value' => $invoiceDiscountValue]);

        $itemTaxes = $this->resolveLineTaxes($validated);
        $quoteNumber = Quotation::generateQuoteNo();
        $status = $validated['status'] ?? 'DRAFT';
        $branchId = \App\Support\BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );

        // A branch-restricted user with no working location would create an
        // unattributed company-level (NULL branch) quotation they cannot see.
        if (!$branchId && \App\Support\BranchScope::accessibleIds() !== null) {
            return response()->json([
                'message' => __('Select a branch before creating a quotation.'),
                'branch_required' => true,
            ], 422);
        }

        $quotation = null;

        $quotation = Idempotent::run($request, Quotation::class, fn () => DB::transaction(function () use ($request, $validated, $quoteNumber, $status, $branchId, $itemTaxes, $invoiceDiscountType, $invoiceDiscountValue, $orderTaxRate) {
            $grossSubtotal = 0;
            $discountTotal = 0;
            $netSubtotal = 0;
            $taxTotal = 0;
            $grandTotal = 0;

            $quotation = Quotation::create([
                ...Idempotent::attribute($request),
                'quote_number' => $quoteNumber,
                'branch_id' => $branchId,
                'customer_id' => $validated['customer_id'] ?? null,
                'sales_person_id' => $validated['sales_person_id'] ?? null,
                'quote_date' => $validated['quote_date'],
                'valid_until' => $validated['valid_until'],
                'status' => $status,
                'invoice_discount_type' => $invoiceDiscountType,
                'invoice_discount_value' => $invoiceDiscountValue,
                'order_tax_rate' => $orderTaxRate,
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            foreach ($validated['items'] as $i => $item) {
                $qty = (float) $item['quantity'];
                $unitPrice = (float) $item['unit_price'];
                $grossBase = $qty * $unitPrice;

                $discountAmount = $this->calculateDiscountAmount(
                    $grossBase,
                    $item['discount_type'],
                    (float) $item['discount_value']
                );

                $line = \App\Support\TaxResolver::computeLine(
                    $grossBase - $discountAmount,
                    $itemTaxes[$i]['rate'],
                    $itemTaxes[$i]['tax_type']
                );
                $netBase = $line['net_base'];
                $taxAmount = $line['tax_amount'];
                $lineTotal = $line['line_total'];

                QuotationItem::create([
                    'quotation_id' => $quotation->id,
                    'product_id' => $item['product_id'],
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_type' => $item['discount_type'],
                    'discount_value' => $item['discount_value'],
                    'discount_amount' => $discountAmount,
                    'tax_rate' => $itemTaxes[$i]['rate'],
                    'tax_rate_id' => $itemTaxes[$i]['tax_rate_id'],
                    'tax_amount' => $taxAmount,
                    'net_base' => $netBase,
                    'line_total' => $lineTotal,
                    'notes' => $item['notes'] ?? null,
                ]);

                $grossSubtotal += $grossBase;
                $discountTotal += $discountAmount;
                $netSubtotal += $netBase;
                $taxTotal += $taxAmount;
                $grandTotal += $lineTotal;
            }

            $invoiceDiscountAmount = $this->calculateDiscountAmount($grandTotal, $invoiceDiscountType, $invoiceDiscountValue);
            $afterInvoiceDiscount = $grandTotal - $invoiceDiscountAmount;
            $orderTaxAmount = $afterInvoiceDiscount * ($orderTaxRate / 100);

            $quotation->update([
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'invoice_discount_amount' => $invoiceDiscountAmount,
                'net_subtotal' => $netSubtotal,
                'tax_total' => $taxTotal,
                'order_tax_amount' => $orderTaxAmount,
                'grand_total' => $afterInvoiceDiscount + $orderTaxAmount,
            ]);

            if ($quotation->wasRecentlyCreated) {
                $this->logAudit('created', $quotation, null, $quotation->fresh()->getAttributes());
            }

            return $quotation;
        }));

        if (! $quotation->wasRecentlyCreated) {
            return $this->storeResponse($quotation, true);
        }

        return $this->storeResponse($quotation, false);
    }

    private function storeResponse(Quotation $quotation, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => __('Quotation created successfully'),
            'replayed' => $replayed,
            'data' => $quotation->load(['customer:id,name,code,phone', 'items.product:id,name,sku', 'salesPerson:id,name']),
        ], 201);
    }

    public function show(Quotation $quotation): JsonResponse
    {
        return response()->json([
            'data' => $this->loadQuotationForResponse($quotation),
        ]);
    }

    public function update(Request $request, Quotation $quotation): JsonResponse
    {
        if (!in_array($quotation->status, ['DRAFT', 'SENT'], true)) {
            return response()->json([
                'message' => __('Only draft or sent quotations can be edited.'),
            ], 422);
        }

        $validated = $request->validate([
            'customer_id' => ['nullable', \App\Support\TenantRule::existsForBranch('customers')],
            'sales_person_id' => ['nullable', \App\Support\TenantRule::companyUser()],
            'quote_date' => ['required', 'date'],
            'valid_until' => ['required', 'date', 'after_or_equal:quote_date'],
            'status' => ['nullable', 'in:DRAFT,SENT'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'invoice_discount_type' => ['nullable', 'in:NONE,FIXED,PERCENTAGE'],
            'invoice_discount_value' => ['nullable', 'numeric', 'min:0'],
            'order_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['required', 'in:NONE,FIXED,PERCENTAGE'],
            'items.*.discount_value' => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
        ]);

        // Lines already on the quotation are grandfathered — newly added
        // inactive products are refused.
        \App\Support\TenantRule::assertActive(
            'products',
            array_column($validated['items'], 'product_id'),
            $quotation->items()->pluck('product_id')->all());

        // Omitted discount/tax fields keep the stored values — an edit
        // that doesn't send them can't silently wipe a converted sale's
        // invoice discount.
        $invoiceDiscountType = $validated['invoice_discount_type'] ?? ($quotation->invoice_discount_type ?: 'NONE');
        $invoiceDiscountValue = array_key_exists('invoice_discount_value', $validated)
            ? (float) $validated['invoice_discount_value']
            : (float) $quotation->invoice_discount_value;
        $orderTaxRate = array_key_exists('order_tax_rate', $validated)
            ? (float) $validated['order_tax_rate']
            : (float) $quotation->order_tax_rate;

        // Lines unchanged from the stored document are exempt — a
        // quantity edit never re-gates a manager-priced line.
        \App\Support\PricingPolicy::assert($validated['items'], 'retail', $quotation->items()->get(), Auth::user(),
            ['invoice_discount_type' => $invoiceDiscountType, 'invoice_discount_value' => $invoiceDiscountValue]);

        $itemTaxes = $this->resolveLineTaxes($validated);
        $oldValues = $quotation->getAttributes();
        $status = $validated['status'] ?? $quotation->status;
        $branchId = \App\Support\BranchScope::writableBranchId($request, $quotation->branch_id);

        DB::transaction(function () use ($validated, $quotation, $oldValues, $status, $branchId, $itemTaxes, $invoiceDiscountType, $invoiceDiscountValue, $orderTaxRate) {
            $grossSubtotal = 0;
            $discountTotal = 0;
            $netSubtotal = 0;
            $taxTotal = 0;
            $grandTotal = 0;

            $quotation->update([
                'branch_id' => $branchId,
                'customer_id' => $validated['customer_id'] ?? null,
                'sales_person_id' => $validated['sales_person_id'] ?? null,
                'quote_date' => $validated['quote_date'],
                'valid_until' => $validated['valid_until'],
                'status' => $status,
                'invoice_discount_type' => $invoiceDiscountType,
                'invoice_discount_value' => $invoiceDiscountValue,
                'order_tax_rate' => $orderTaxRate,
                'notes' => $validated['notes'] ?? null,
            ]);

            // Replace items
            $quotation->items()->delete();

            foreach ($validated['items'] as $i => $item) {
                $qty = (float) $item['quantity'];
                $unitPrice = (float) $item['unit_price'];
                $grossBase = $qty * $unitPrice;

                $discountAmount = $this->calculateDiscountAmount(
                    $grossBase,
                    $item['discount_type'],
                    (float) $item['discount_value']
                );

                $line = \App\Support\TaxResolver::computeLine(
                    $grossBase - $discountAmount,
                    $itemTaxes[$i]['rate'],
                    $itemTaxes[$i]['tax_type']
                );
                $netBase = $line['net_base'];
                $taxAmount = $line['tax_amount'];
                $lineTotal = $line['line_total'];

                QuotationItem::create([
                    'quotation_id' => $quotation->id,
                    'product_id' => $item['product_id'],
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_type' => $item['discount_type'],
                    'discount_value' => $item['discount_value'],
                    'discount_amount' => $discountAmount,
                    'tax_rate' => $itemTaxes[$i]['rate'],
                    'tax_rate_id' => $itemTaxes[$i]['tax_rate_id'],
                    'tax_amount' => $taxAmount,
                    'net_base' => $netBase,
                    'line_total' => $lineTotal,
                    'notes' => $item['notes'] ?? null,
                ]);

                $grossSubtotal += $grossBase;
                $discountTotal += $discountAmount;
                $netSubtotal += $netBase;
                $taxTotal += $taxAmount;
                $grandTotal += $lineTotal;
            }

            $invoiceDiscountAmount = $this->calculateDiscountAmount($grandTotal, $invoiceDiscountType, $invoiceDiscountValue);
            $afterInvoiceDiscount = $grandTotal - $invoiceDiscountAmount;
            $orderTaxAmount = $afterInvoiceDiscount * ($orderTaxRate / 100);

            $quotation->update([
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'invoice_discount_amount' => $invoiceDiscountAmount,
                'net_subtotal' => $netSubtotal,
                'tax_total' => $taxTotal,
                'order_tax_amount' => $orderTaxAmount,
                'grand_total' => $afterInvoiceDiscount + $orderTaxAmount,
            ]);

            $this->logAudit('updated', $quotation, $oldValues, $quotation->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Quotation updated successfully'),
            'data' => $this->loadQuotationForResponse($quotation->fresh()),
        ]);
    }

    public function destroy(Quotation $quotation): JsonResponse
    {
        if ($quotation->status === 'CONVERTED') {
            return response()->json([
                'message' => __('Cannot delete a converted quotation.'),
            ], 422);
        }

        $oldValues = $quotation->getAttributes();
        $quoteNumber = $quotation->quote_number;

        DB::transaction(function () use ($quotation, $oldValues, $quoteNumber) {
            $quotation->delete();

            $this->logAudit('deleted', null, $oldValues, null, $quoteNumber);
        });

        return response()->json(['message' => __('Quotation moved to recycle bin successfully')]);
    }

    public function pdf(Quotation $quotation)
    {
        $quotation->load([
            'customer',
            'branch:id,name,code',
            'creator:id,name',
            'salesPerson:id,name',
            'items.product:id,name,sku,barcode,track_stock,tax_rate_id,tax_type',
        ]);

        $company = Company::find($quotation->company_id);
        $branding = $this->resolveCompanyBranding($company);
        $currencyCode = $company?->default_currency_code ?: '';
        $precision = (int) ($company?->default_currency_precision ?? 2);

        $branchId = $quotation->branch_id ?: session('current_branch_id');

        // Attach current stock status for display
        $quotation->items->transform(function ($item) use ($branchId) {
            $product = $item->product;
            $availableQty = 0;
            if ($product && $product->track_stock) {
                $masterStock = MasterProductStock::getOrCreateForProduct($product->id, $branchId);
                $availableQty = (float) $masterStock->available_quantity;
            }
            $item->available_qty = $availableQty;
            $item->out_of_stock = $product && $product->track_stock && $availableQty <= 0;
            return $item;
        });

        $pdf = Pdf::loadView('quotations.pdf', [
            'quotation' => $quotation,
            'company' => $company,
            'logoBase64' => $branding['logoBase64'],
            'logoMime' => $branding['logoMime'],
            'currencyCode' => $currencyCode,
            'precision' => $precision,
        ]);

        return $pdf->stream("quotation-{$quotation->quote_number}.pdf");
    }

    public function send(Quotation $quotation): JsonResponse
    {
        if (!in_array($quotation->status, ['DRAFT', 'SENT'], true)) {
            return response()->json([
                'message' => __('Only draft quotations can be sent.'),
            ], 422);
        }

        $oldValues = $quotation->getAttributes();
        DB::transaction(function () use ($quotation, $oldValues) {
            $quotation->update(['status' => 'SENT']);
            $this->logAudit('sent', $quotation, $oldValues, $quotation->fresh()->getAttributes());
        });

        app(\App\Support\NotificationDispatcher::class)->trigger('quotation_sent', $quotation->fresh());

        return response()->json([
            'message' => __('Quotation marked as sent'),
            'data' => $quotation->fresh(),
        ]);
    }

    public function convertToSale(Request $request, Quotation $quotation): JsonResponse
    {
        if (!in_array($quotation->status, ['DRAFT', 'SENT', 'ACCEPTED'], true)) {
            return response()->json([
                'message' => __('Only draft, sent, or accepted quotations can be converted to a sale.'),
            ], 422);
        }

        $branchId = $quotation->branch_id ?: session('current_branch_id');
        $invoiceNo = Sale::generateInvoiceNo();

        $quotation->load(['items.product', 'customer']);

        // Check stock availability for all items — block entirely on any shortage
        $shortages = [];
        foreach ($quotation->items as $item) {
            $product = $item->product;
            if (!$product || !$product->track_stock) {
                continue;
            }

            $qty = (float) $item->quantity;
            $masterStock = MasterProductStock::getOrCreateForProduct($product->id, $branchId);
            $availableQty = (float) $masterStock->available_quantity;

            if ($availableQty < $qty) {
                $shortages[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                    'quoted_qty' => $qty,
                    'available_qty' => $availableQty,
                    'shortfall' => $qty - $availableQty,
                ];
            }
        }

        if (!empty($shortages)) {
            return response()->json([
                'message' => __('Some quoted items are out of stock or insufficient. Please restock before converting.'),
                'data' => ['shortages' => $shortages],
            ], 422);
        }

        // Expiry is enforced inside the transaction on the batches actually
        // deducted — expired stock never leaves the building, so there is
        // no confirm_expired override.

        $sale = null;

        DB::transaction(function () use ($quotation, $branchId, $invoiceNo, &$sale) {
            // A second concurrent convert must not deduct stock / post a
            // second sale from the same quotation.
            \App\Support\StateLock::assert($quotation, ['DRAFT', 'SENT', 'ACCEPTED'], 'This quotation has already been converted.');

            $grossSubtotal = 0;
            $discountTotal = 0;
            $netSubtotal = 0;
            $taxTotal = 0;
            $grandTotal = 0;

            $sale = Sale::create([
                'invoice_no' => $invoiceNo,
                'branch_id' => $branchId,
                'customer_id' => $quotation->customer_id,
                'sales_person_id' => $quotation->sales_person_id,
                'sale_date' => now()->toDateString(),
                'status' => 'COMPLETED',
                'notes' => $quotation->notes,
                'created_by' => Auth::id(),
            ]);

            foreach ($quotation->items as $item) {
                $product = $item->product;
                $qty = (float) $item->quantity;
                $unitPrice = (float) $item->unit_price;
                $grossBase = $qty * $unitPrice;

                $discountAmount = $this->calculateDiscountAmount(
                    $grossBase,
                    $item->discount_type,
                    (float) $item->discount_value
                );

                // The item's stored tax snapshot is authoritative — copied
                // verbatim so inclusive-priced lines convert correctly.
                $netBase = (float) $item->net_base;
                $taxRate = (float) $item->tax_rate;
                $taxAmount = (float) $item->tax_amount;
                $lineTotal = (float) $item->line_total;

                // Assign batch via FEFO for stock-tracked products
                $batchId = null;
                $batchSplits = [];
                // Cost at the product's weighted average — the same costing
                // model SaleController uses; the first batch's unit_cost
                // would misstate COGS on multi-batch lines.
                $wac = (float) ($product?->weighted_average_cost ?? 0);
                $unitCost = $wac > 0 ? $wac : (float) ($product?->cost_price ?? 0);

                if ($product && $product->track_stock) {
                    // Expired stock can never be converted out — and batches
                    // must come from this sale's location.
                    BatchExpiryPolicy::assertNotOnlyExpiredStock($product, $branchId, $qty);
                    $remainingQty = $qty;
                    $batches = BatchExpiryPolicy::scopeSellable(
                        ProductBatch::where('product_id', $product->id)
                            ->where('current_quantity', '>', 0)
                            ->when($branchId !== null,
                                fn ($q) => $q->where('branch_id', $branchId),
                                fn ($q) => $q->whereNull('branch_id'))
                    )
                        // FEFO: dated batches first (NULLs sort first on
                        // ASC — IS NULL → 0/1 keeps them last).
                        ->orderByRaw('expiry_date IS NULL')
                        ->orderBy('expiry_date', 'asc')
                        ->get();

                    foreach ($batches as $batch) {
                        if ($remainingQty <= 0) {
                            break;
                        }
                        $batchQty = min((float) $batch->current_quantity, $remainingQty);
                        // Atomic guarded decrement — on failure a concurrent
                        // movement drained this batch, so take what remains.
                        if ($batchQty <= 0 || ! $batch->subtractQuantityIfAvailable($batchQty)) {
                            $batch->refresh();
                            $batchQty = min((float) $batch->current_quantity, $remainingQty);
                            if ($batchQty <= 0 || ! $batch->subtractQuantityIfAvailable($batchQty)) {
                                continue;
                            }
                        }

                        if (!$batchId) {
                            $batchId = $batch->id;
                        }

                        $batchSplits[] = ['batch_id' => $batch->id, 'quantity' => $batchQty, 'batch_number' => $batch->batch_number];
                        $remainingQty -= $batchQty;
                    }
                }

                $saleItem = SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $item->product_id,
                    'batch_id' => $batchId,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'unit_cost' => $unitCost,
                    'discount_type' => $item->discount_type,
                    'discount_value' => $item->discount_value,
                    'discount_amount' => $discountAmount,
                    'tax_rate' => $taxRate,
                    'tax_rate_id' => $item->tax_rate_id,
                    'tax_amount' => $taxAmount,
                    'net_base' => $netBase,
                    'line_total' => $lineTotal,
                    'notes' => $item->notes ?? null,
                ]);

                // Per-batch attribution — pro-rata returns + reversals.
                if ($batchSplits) {
                    \App\Models\POSbot\SaleItemBatch::recordFor($saleItem, $batchSplits);
                }

                $grossSubtotal += $grossBase;
                $discountTotal += $discountAmount;
                $netSubtotal += $netBase;
                $taxTotal += $taxAmount;
                $grandTotal += $lineTotal;

                // Deduct stock — atomic guarded decrement: a concurrent
                // sale that drained the stock rolls the conversion back
                // to a 422 instead of overselling.
                if ($product && $product->track_stock) {
                    $masterStock = MasterProductStock::getOrCreateForProduct($product->id, $branchId);
                    if (! $masterStock->subtractQuantityIfAvailable($qty)) {
                        throw new HttpResponseException(response()->json([
                            'message' => __('Insufficient stock for product :p1. Available: ', ['p1' => $product->name]).(float) $masterStock->fresh()->available_quantity.", Requested: {$qty}",
                        ], 422));
                    }
                    $customer = $quotation->customer;
                    foreach (\App\Models\POSbot\SaleItemBatch::movementPayloads($batchSplits, $qty, (float) $masterStock->quantity, [
                        'product_id' => $item->product_id,
                        'branch_id' => $branchId,
                        'movement_type' => 'POS_SALE',
                        'reference_no' => $invoiceNo,
                        'reference_type' => 'SALE',
                        'party_name' => $customer?->name ?? 'Walk-in Customer',
                        'unit_cost' => $unitCost,
                        'notes' => "Sale from quotation {$quotation->quote_number}: {$invoiceNo}",
                    ]) as $movementPayload) {
                        StockMovement::log($movementPayload);
                    }
                }
            }

            $invoiceDiscountType = $quotation->invoice_discount_type ?: 'NONE';
            $invoiceDiscountValue = (float) $quotation->invoice_discount_value;
            $invoiceDiscountAmount = $this->calculateDiscountAmount($grandTotal, $invoiceDiscountType, $invoiceDiscountValue);
            $afterInvoiceDiscount = $grandTotal - $invoiceDiscountAmount;
            $orderTaxRate = (float) $quotation->order_tax_rate;
            $orderTaxAmount = $afterInvoiceDiscount * ($orderTaxRate / 100);
            $finalGrandTotal = $afterInvoiceDiscount + $orderTaxAmount;

            // Conversion mints a fully-unpaid completed sale — the whole
            // total becomes receivable, so the credit ceiling applies.
            \App\Support\CreditPolicy::assertCanExtend($quotation->customer_id, $finalGrandTotal, $sale->id);

            $sale->update([
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'invoice_discount_type' => $invoiceDiscountType,
                'invoice_discount_value' => $invoiceDiscountValue,
                'invoice_discount_amount' => $invoiceDiscountAmount,
                'net_subtotal' => $netSubtotal,
                'tax_total' => $taxTotal,
                'order_tax_rate' => $orderTaxRate,
                'order_tax_amount' => $orderTaxAmount,
                'grand_total' => $finalGrandTotal,
                'amount_paid' => 0,
                'balance_due' => $finalGrandTotal,
                'payment_status' => 'UNPAID',
            ]);

            $quotation->update([
                'status' => 'CONVERTED',
                'converted_sale_id' => $sale->id,
            ]);

            $this->logAudit('converted', $quotation, null, $quotation->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Quotation converted to sale successfully.'),
            'data' => [
                'sale' => $sale->load(['customer:id,name,code,phone', 'items.product:id,name,sku', 'salesPerson:id,name']),
                'quotation' => $quotation->fresh(),
            ],
        ], 201);
    }

    private function loadQuotationForResponse(Quotation $quotation): Quotation
    {
        $quotation->load([
            'customer',
            'branch:id,name,code',
            'creator:id,name',
            'salesPerson:id,name',
            'items.product:id,name,sku,barcode,track_stock,lot_batch_tracking,tax_rate_id,tax_type',
            'convertedSale:id,invoice_no,status,grand_total',
        ]);

        $branchId = $quotation->branch_id ?: session('current_branch_id');

        $quotation->items->transform(function ($item) use ($branchId) {
            $product = $item->product;
            $availableQty = 0;

            if ($product && $product->track_stock) {
                $masterStock = MasterProductStock::getOrCreateForProduct($product->id, $branchId);
                $availableQty = (float) $masterStock->available_quantity;
            }

            $item->available_qty = $availableQty;
            $item->out_of_stock = $product && $product->track_stock && $availableQty <= 0;

            return $item;
        });

        return $quotation;
    }

    private function resolveCompanyBranding(?Company $company): array
    {
        $logoBase64 = null;
        $logoMime = 'image/png';

        if ($company) {
            [$logoBase64, $logoMime] = $this->loadBrandingAsset(
                $company->getAttributes()['logo_path'] ?? null,
                'logos',
                $logoMime,
            );
        }

        return [
            'logoBase64' => $logoBase64,
            'logoMime' => $logoMime,
        ];
    }

    private function loadBrandingAsset(?string $rawPath, string $folder, string $defaultMime): array
    {
        if (!$rawPath) {
            return [null, $defaultMime];
        }

        $relativePath = $this->normalizeBrandingAssetPath($rawPath, $folder);
        $fullPath = public_path($relativePath);

        if (!file_exists($fullPath)) {
            $fullPath = storage_path('app/public/' . $relativePath);
        }

        if (!file_exists($fullPath)) {
            return [null, $defaultMime];
        }

        $base64 = base64_encode(file_get_contents($fullPath));
        $mime = $defaultMime;
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = finfo_file($finfo, $fullPath);
        finfo_close($finfo);
        if ($detectedMime) {
            $mime = $detectedMime;
        }

        return [$base64, $mime];
    }

    private function normalizeBrandingAssetPath(string $path, string $folder): string
    {
        if (str_starts_with($path, '//')) {
            $path = 'https:' . $path;
        }

        if (filter_var($path, FILTER_VALIDATE_URL)) {
            $path = parse_url($path, PHP_URL_PATH) ?: $path;
        }

        if (preg_match('#(?:^|/)storage/' . preg_quote($folder, '#') . '/(.+)$#', $path, $matches)
            || preg_match('#(?:^|/)' . preg_quote($folder, '#') . '/(.+)$#', $path, $matches)) {
            return $folder . '/' . $matches[1];
        }

        $path = ltrim($path, '/');
        $path = preg_replace('#^storage/#', '', $path);
        $path = preg_replace('#^public/#', '', $path);

        return $path;
    }

    /**
     * Resolve the authoritative tax for each submitted quotation line — same
     * policy as sales: a submitted tax_rate_id that differs from the product's
     * configured rate requires sales.tax_override; the numeric tax_rate request
     * field is never trusted.
     *
     * @return array<int, array{rate: float, tax_rate_id: int|null, tax_type: string}>
     */
    private function resolveLineTaxes(array $validated): array
    {
        $canOverride = (bool) (Auth::user()?->hasPermission('sales.tax_override'));
        $products = Product::whereIn('id',
            collect($validated['items'])->pluck('product_id')->unique()->all()
        )->with('taxRate.subTaxes:id,rate,is_active')->get()->keyBy('id');

        $resolved = [];
        $violations = [];

        foreach ($validated['items'] as $i => $item) {
            $product = $products->get((int) $item['product_id']);
            $taxType = ($product?->tax_type === 'inclusive') ? 'inclusive' : 'exclusive';
            $submitted = !empty($item['tax_rate_id']) ? (int) $item['tax_rate_id'] : null;
            $expectedId = $product?->tax_rate_id ? (int) $product->tax_rate_id : null;

            if ($submitted !== null) {
                if ($submitted !== $expectedId && ! $canOverride) {
                    $violations[] = ($product?->name ?? "Item " . ($i + 1)) . ': tax rate change requires sales.tax_override';
                }
                $rate = \App\Support\TaxResolver::find($submitted);
                $resolved[$i] = [
                    'rate' => $rate?->effectiveRate() ?? 0.0,
                    'tax_rate_id' => $rate?->id,
                    'tax_type' => $taxType,
                ];
            } else {
                $resolved[$i] = \App\Support\TaxResolver::forItem($product);
            }
        }

        if ($violations) {
            throw new HttpResponseException(response()->json([
                'message' => __("Changing a line's tax rate requires the sales.tax_override permission."),
                'tax_override_required' => true,
                'violations' => $violations,
            ], 403));
        }

        return $resolved;
    }

    private function calculateDiscountAmount(float $grossBase, string $discountType, float $discountValue): float
    {
        if ($discountType === 'NONE') {
            return 0;
        }

        if ($discountType === 'PERCENTAGE') {
            return min($grossBase, $grossBase * ($discountValue / 100));
        }

        if ($discountType === 'FIXED') {
            return min($grossBase, $discountValue);
        }

        return 0;
    }

    private function logAudit(string $action, ?Quotation $quotation, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $quotation?->company_id ?? session('current_company_id'),
            'branch_id' => $quotation?->branch_id ?? session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'quotation',
            'action' => $action,
            'subject_type' => 'Quotation',
            'subject_id' => $quotation?->id,
            'subject_name' => $subjectName ?? ($quotation?->quote_number ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $quotation?->quote_number),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown quotation';

        return match ($action) {
            'created' => "Created quotation \"{$name}\"",
            'updated' => "Updated quotation \"{$name}\"",
            'deleted' => "Deleted quotation \"{$name}\"",
            'sent' => "Sent quotation \"{$name}\"",
            'converted' => "Converted quotation \"{$name}\" to sale",
            default => "{$action} quotation \"{$name}\"",
        };
    }
}
