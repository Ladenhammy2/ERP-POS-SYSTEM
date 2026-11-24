<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SaleItemBatch;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SalesReturnItem;
use App\Models\POSbot\Quotation;
use App\Models\POSbot\QuotationItem;
use App\Models\POSbot\Proforma;
use App\Models\POSbot\ProformaItem;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\StockMovement;
use App\Models\HRMbot\AuditLog;
use App\Models\Company;
use App\Models\POSbot\PosRegister;
use App\Support\AccountingPoster;
use App\Support\Idempotent;
use App\Support\StateLock;
use App\Support\BatchExpiryPolicy;
use App\Support\CreditPolicy;
use App\Support\TaxResolver;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use App\Support\TableParams;

class SaleController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    /**
     * Offline-synced sales may post their true occurred_at up to this many
     * days back without sales.backdate — the window bounds how stale a
     * replay can be while still being a plausible network outage.
     */
    private const OFFLINE_BACKDATE_DAYS = 7;

    protected function saleExportColumns(): array
    {
        return [
            ['key' => 'invoice_no', 'label' => __('Invoice No')],
            ['key' => 'sale_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'customer.name', 'label' => __('Customer')],
            ['key' => 'branch.name', 'label' => __('Branch'), 'value' => fn ($row) => $row->branch->name ?? 'Company-level'],
            ['key' => 'payment_methods', 'label' => __('Payment Methods')],
            ['key' => 'payment_status', 'label' => __('Payment Status')],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'grand_total', 'label' => __('Total'), 'format' => 'money'],
            ['key' => 'amount_paid', 'label' => __('Paid'), 'format' => 'money'],
            ['key' => 'balance_due', 'label' => 'Due', 'format' => 'money'],
            ['key' => 'creator.name', 'label' => __('Added By')],
            ['key' => 'created_at', 'label' => __('Added On'), 'format' => 'datetime'],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = Sale::query()
            ->with(['customer:id,name,code,phone,credit_balance', 'creator:id,name', 'salesPerson:id,name', 'branch:id,name,code', 'payments:id,sale_id,payment_method']);

        // Column names are qualified (`sales.*`) because the large-page path
        // joins customers/users, where several of these names collide.
        // Comma lists are supported so "live sales" (completed + returned)
        // can be filtered as one bucket.
        if ($request->filled('status')) {
            $statuses = array_filter(explode(',', $request->status));
            $query->whereIn('sales.status', $statuses);
        }

        if ($request->filled('payment_status')) {
            $query->where('sales.payment_status', $request->payment_status);
        }

        if ($request->filled('payment_method')) {
            $method = $request->payment_method;
            $query->whereHas('payments', fn ($q) => $q->where('payment_method', $method));
        }

        if ($request->filled('price_type')) {
            $query->where('sales.price_type', $request->price_type);
        }

        if ($request->filled('customer_id')) {
            $query->where('sales.customer_id', $request->customer_id);
        }

        if ($request->filled('branch_id')) {
            $branchId = (int) $request->branch_id;
            if ($branchId === 0) {
                \App\Support\BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('sales.branch_id');
            } else {
                \App\Support\BranchScope::assertCanAccess($branchId);
                $query->where('sales.branch_id', $branchId);
            }
        }

        if ($request->filled('added_by')) {
            $query->where('sales.created_by', $request->added_by);
        }

        if ($request->filled('date_from')) {
            $query->where('sales.sale_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('sales.sale_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('sales.invoice_no', 'like', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                  });
            });
        }

        $this->applySort($query, $request, [
            'invoice_no' => 'sales.invoice_no',
            'sale_date' => 'sales.sale_date',
            'grand_total' => 'sales.grand_total',
            'amount_paid' => 'sales.amount_paid',
            'balance_due' => 'sales.balance_due',
            'payment_status' => 'sales.payment_status',
            'status' => 'sales.status',
            'price_type' => 'sales.price_type',
            'created_at' => 'sales.created_at',
        ]);

        if ($resp = $this->maybeExport($request, $query, $this->saleExportColumns(), 'sales', 'Sales')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 50);

        // Large pages ('All' / >500): hydrate + toArray on tens of thousands
        // of Eloquent models is the dominant cost — serialize flat rows instead.
        $sales = $perPage > 500
            ? $this->indexFlat($query, $perPage)
            : $query->paginate($perPage);

        if ($request->boolean('with_counts')) {
            // Tab badges: totals per status under the same scope + date range,
            // ignoring the column filters (matches the previous client counts).
            $counts = Sale::query()
                ->when($request->filled('date_from'), fn ($q) => $q->where('sale_date', '>=', $request->date_from))
                ->when($request->filled('date_to'), fn ($q) => $q->where('sale_date', '<=', $request->date_to))
                ->selectRaw('status, COUNT(*) as c')
                ->groupBy('status')
                ->pluck('c', 'status');

            return response()->json(array_merge($sales->toArray(), ['status_counts' => $counts]));
        }

        return response()->json($sales);
    }

    /**
     * Flat serialization for very large pages: same filters/sort already
     * applied on $query, but relations are inlined as joins/scalar subquery
     * so rows skip Eloquent hydration and model serialization.
     */
    private function indexFlat($query, int $perPage)
    {
        $flat = $query->toBase()
            ->leftJoin('customers', 'customers.id', '=', 'sales.customer_id')
            ->leftJoin('users as sale_creators', 'sale_creators.id', '=', 'sales.created_by')
            ->leftJoin('users as sale_people', 'sale_people.id', '=', 'sales.sales_person_id')
            ->leftJoin('branches as sale_branches', 'sale_branches.id', '=', 'sales.branch_id')
            ->select('sales.*')
            ->addSelect([
                'customers.name as customer_name',
                'customers.code as customer_code',
                'customers.phone as customer_phone',
                'sale_creators.name as creator_name',
                'sale_people.name as sales_person_name',
                'sale_branches.name as branch_name',
                'sale_branches.code as branch_code',
            ])
            ->selectSub(
                SalePayment::whereColumn('sale_id', 'sales.id')
                    ->selectRaw('group_concat(distinct payment_method)'),
                'payment_methods_csv'
            );

        $sales = $flat->paginate($perPage);
        $sales->getCollection()->transform(function ($r) {
            $row = (array) $r;
            unset(
                $row['customer_name'], $row['customer_code'], $row['customer_phone'],
                $row['creator_name'], $row['sales_person_name'], $row['payment_methods_csv'],
                $row['branch_name'], $row['branch_code']
            );
            $row['branch'] = $r->branch_id ? [
                'id' => $r->branch_id, 'name' => $r->branch_name, 'code' => $r->branch_code,
            ] : null;
            $row['customer'] = $r->customer_id ? [
                'id' => $r->customer_id, 'name' => $r->customer_name,
                'code' => $r->customer_code, 'phone' => $r->customer_phone,
            ] : null;
            $row['creator'] = $r->created_by ? ['id' => $r->created_by, 'name' => $r->creator_name] : null;
            $row['sales_person'] = $r->sales_person_id ? ['id' => $r->sales_person_id, 'name' => $r->sales_person_name] : null;
            $row['payment_methods'] = $r->payment_methods_csv ? explode(',', $r->payment_methods_csv) : [];
            return $row;
        });

        return $sales;
    }

    public function nextInvoiceNo(): JsonResponse
    {
        return response()->json([
            'data' => ['invoice_no' => Sale::peekInvoiceNo()],
        ]);
    }

    public function nextDraftNo(): JsonResponse
    {
        return response()->json([
            'data' => ['invoice_no' => Sale::peekDraftNo()],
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

        $products = Product::query()
            ->when($productIds->isNotEmpty(), fn ($q) => $q->whereIn('id', $productIds))
            ->when($productIds->isEmpty(), fn ($q) => $q->where(function ($sq) use ($search) {
                $sq->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%")
                  ->orWhere('barcode', 'like', "%{$search}%");
            }))
            ->with('taxRate.subTaxes:id,rate,is_active')
            ->limit(50)
            ->get(['id', 'name', 'sku', 'barcode', 'selling_price', 'wholesale_price', 'cost_price', 'tax_class', 'tax_inclusive', 'tax_rate_id', 'tax_type', 'track_stock', 'lot_batch_tracking']);

        // Cost/margin data is catalog-level information — this endpoint only
        // requires sales.create, so cashiers must not see it. Keys stay in
        // the payload (null) to keep the response shape stable.
        $canSeeCost = (bool) $request->user()?->hasPermission('products.view');

        $result = $products->map(function ($product) use ($branchId, $canSeeCost) {
            $masterStock = MasterProductStock::getOrCreateForProduct($product->id, $branchId);
            $availableQty = (float) $masterStock->available_quantity;

            $batches = [];
            if ($product->lot_batch_tracking) {
                $batches = BatchExpiryPolicy::scopeSellable(
                    ProductBatch::where('product_id', $product->id)
                        ->where('current_quantity', '>', 0)
                        // Only batches at the sale's effective location — the sale
                        // will stamp $branchId (NULL = Head Office), so foreign
                        // batches must not be offered.
                        ->where(fn ($q) => $branchId
                            ? $q->where('branch_id', $branchId)
                            : $q->whereNull('branch_id'))
                )
                    ->orderByRaw('expiry_date IS NULL')
                    ->orderBy('expiry_date', 'asc')
                    ->get(['id', 'batch_number', 'expiry_date', 'current_quantity', 'unit_cost'])
                    ->map(function ($b) use ($canSeeCost) {
                        return [
                            'id' => $b->id,
                            'batch_number' => $b->batch_number,
                            'expiry_date' => $b->expiry_date?->format('Y-m-d'),
                            'current_quantity' => (float) $b->current_quantity,
                            'unit_cost' => $canSeeCost ? (float) $b->unit_cost : null,
                        ];
                    });
            }

            return [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'selling_price' => (float) $product->selling_price,
                'wholesale_price' => (float) $product->wholesale_price,
                'cost_price' => $canSeeCost ? (float) $product->cost_price : null,
                'tax_class' => $product->tax_class,
                'tax_inclusive' => (bool) $product->tax_inclusive,
                'tax_rate_id' => $product->tax_rate_id,
                'tax_rate' => \App\Support\TaxResolver::forItem($product)['rate'],
                'tax_type' => $product->tax_type ?? 'exclusive',
                'track_stock' => (bool) $product->track_stock,
                'lot_batch_tracking' => (bool) $product->lot_batch_tracking,
                'available_qty' => $availableQty,
                'out_of_stock' => $product->track_stock && $availableQty <= 0,
                'batches' => $batches,
            ];
        });

        return response()->json(['data' => $result]);
    }

    /**
     * Return the most recent unit prices charged to a given customer for one
     * or more products. Used by the sale creation form to display "previous
     * price" hints below the unit price field.
     */
    public function customerProductPrice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', \App\Support\TenantRule::existsForBranch('customers')],
            'product_ids' => ['required', 'string', 'max:2000'],
        ]);

        $customerId = (int) $validated['customer_id'];
        $productIds = collect(explode(',', $validated['product_ids']))
            ->map(fn ($id) => (int) trim($id))
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if (empty($productIds)) {
            return response()->json(['data' => []]);
        }

        // Fetch the most recent completed/draft sale item for each product
        // for this customer. We join through sales to scope by customer_id and
        // order by sales.sale_date desc then sale_items.id desc to get the latest.
        // sale_items has no company_id column — scope through the parent sale.
        $items = SaleItem::query()
            ->select('sale_items.id', 'sale_items.sale_id', 'sale_items.product_id', 'sale_items.unit_price', 'sale_items.quantity', 'sale_items.discount_type', 'sale_items.discount_value')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')->whereNull('sales.deleted_at')
            ->where('sales.company_id', \App\Support\BranchScope::companyId())
            ->whereIn('sale_items.product_id', $productIds)
            ->where('sales.customer_id', $customerId)
            ->whereIn('sales.status', ['COMPLETED', 'DRAFT'])
            ->orderByDesc('sales.sale_date')
            ->orderByDesc('sale_items.id')
            ->with(['sale:id,invoice_no,sale_date,status'])
            ->get();

        // Keep only the latest entry per product_id.
        $latestByProduct = [];
        foreach ($items as $item) {
            $pid = $item->product_id;
            if (!isset($latestByProduct[$pid])) {
                $latestByProduct[$pid] = [
                    'product_id' => $pid,
                    'unit_price' => (float) $item->unit_price,
                    'quantity' => (float) $item->quantity,
                    'discount_type' => $item->discount_type,
                    'discount_value' => (float) $item->discount_value,
                    'invoice_no' => $item->sale?->invoice_no,
                    'sale_date' => $item->sale?->sale_date,
                    'status' => $item->sale?->status,
                ];
            }
        }

        return response()->json(['data' => array_values($latestByProduct)]);
    }

    public function store(Request $request): JsonResponse
    {
        // Replayed checkout (double-click, retry, resent POST): answer with
        // the sale the first request created — never a second invoice.
        if ($existing = Idempotent::existing(Sale::class, $request)) {
            return $this->storeResponse($existing, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'customer_id' => ['nullable', \App\Support\TenantRule::existsForBranch('customers')],
            'sales_person_id' => ['nullable', \App\Support\TenantRule::companyUser()],
            'sale_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:sale_date'],
            'price_type' => ['nullable', 'in:retail,wholesale'],
            'status' => ['required', 'in:DRAFT,COMPLETED'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['nullable', 'integer', 'min:1'],
            'items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'items.*.batch_id' => ['nullable', \App\Support\TenantRule::exists('product_batches')],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['required', 'in:NONE,FIXED,PERCENTAGE'],
            'items.*.discount_value' => ['required', 'numeric', 'min:0'],
            // tax_rate is a legacy client field — accepted for compat but
            // never trusted; the applied rate is resolved from tax_rates.
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
            'invoice_discount_type' => ['nullable', 'in:NONE,FIXED,PERCENTAGE'],
            'invoice_discount_value' => ['nullable', 'numeric', 'min:0'],
            'promo_codes' => ['nullable', 'array'],
            'promo_codes.*' => ['string', 'max:64'],
            'points_to_redeem' => ['nullable', 'integer', 'min:0'],
            'order_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'order_tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
            'shipping_address' => ['nullable', 'string', 'max:500'],
            'shipping_charges' => ['nullable', 'numeric', 'min:0'],
            'shipping_status' => ['nullable', 'in:PENDING,IN_TRANSIT,DELIVERED,CANCELLED'],
            'delivered_to' => ['nullable', 'string', 'max:255'],
            'delivery_person' => ['nullable', 'string', 'max:255'],
            'shipping_document' => ['nullable', 'string', 'max:255'],
            'payment' => ['nullable', 'array', 'max:50'],
            'payment.enabled' => ['nullable', 'boolean'],
            'payment.method' => ['nullable', 'required_if:payment.enabled,true', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED,STORE_CREDIT'],
            'payment.payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule()],
            'payment.reference_no' => ['nullable', 'string', 'max:255'],
            'payment.amount' => ['nullable', 'required_if:payment.enabled,true', 'numeric', 'min:0'],
            'payment.date' => ['nullable', 'required_if:payment.enabled,true', 'date'],
            'payment.notes' => ['nullable', 'string', 'max:2000'],
            // POS offline-sync fields — validated here but only honored
            // when the request carries the server-side offline_sync
            // attribute (set by OfflineSyncController on the fabricated
            // request; Symfony attributes are not populated from client
            // input, so a forged POST can never enable them).
            'offline_ref' => ['nullable', 'string', 'max:64'],
            'occurred_at' => ['nullable', 'date'],
            'register_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $offlineSync = $request->attributes->get('offline_sync') === true;
        $offlineRef = $offlineSync ? ($validated['offline_ref'] ?? null) : null;
        $occurredAt = $offlineSync ? ($validated['occurred_at'] ?? null) : null;
        // Forced-through stock issues accumulate on the request's attribute
        // bag — the bag object is shared across nested closures, so warnings
        // raised inside the sale transaction survive to the sync response.
        $offlineWarn = function (string $msg) use ($request) {
            $w = $request->attributes->get('offline_warnings', []);
            $w[] = $msg;
            $request->attributes->set('offline_warnings', $w);
        };

        // Store credit settles from the customer's held balance — a walk-in
        // has none to redeem.
        if (($validated['payment']['method'] ?? null) === 'STORE_CREDIT' && empty($validated['customer_id'])) {
            return response()->json([
                'message' => __('Store credit payments require a named customer on the sale.'),
            ], 422);
        }

        // Inactive products are hidden from pickers but remain valid
        // exists targets — a crafted request could sell discontinued
        // stock. Refuse them here.
        \App\Support\TenantRule::assertActive('products', array_column($validated['items'], 'product_id'));

        // A cashier may only attribute a sale to themselves — picking another
        // company user would spoof commission/activity reports. sales.manage
        // holders (managers ringing up for a cashier) are the exception.
        if (! empty($validated['sales_person_id'])
            && (int) $validated['sales_person_id'] !== (int) Auth::id()
            && ! Auth::user()->hasPermission('sales.manage')) {
            return response()->json([
                'message' => __('Attributing a sale to another salesperson requires the sales.manage permission.'),
            ], 403);
        }

        // Client-controlled dates rewrite daily/Z reports — gated.
        // Offline replays carry the genuine sale timestamp (not a backdating
        // attempt): inside the configured window the assertion is relaxed and
        // the exception is audit-logged; older timestamps still need
        // sales.backdate, and a future occurred_at is never trusted.
        $offlineWithinWindow = $offlineSync && $occurredAt
            && \Carbon\Carbon::parse($occurredAt)->lte(now()->addDay())
            && \Carbon\Carbon::parse($occurredAt)->gte(now()->subDays(self::OFFLINE_BACKDATE_DAYS)->startOfDay());
        if (! $offlineWithinWindow) {
            \App\Support\BackdatePolicy::assert($validated['sale_date'], 'sale date');
            \App\Support\BackdatePolicy::assert($validated['payment']['date'] ?? null, 'payment date');
        }

        [$itemTaxRates, $orderTaxRateModel] = $this->resolveTaxOverrides($validated);

        $invoiceDiscountType = $validated['invoice_discount_type'] ?? 'NONE';
        $invoiceDiscountValue = (float) ($validated['invoice_discount_value'] ?? 0);
        $shippingCharges = (float) ($validated['shipping_charges'] ?? 0);

        // Terminal-computed prices/discounts are untrusted input — below-
        // catalog or below-cost lines and discounts past the company cap
        // require the matching override permission.
        \App\Support\PricingPolicy::assert(
            $validated['items'],
            $validated['price_type'] ?? 'retail',
            null,
            Auth::user(),
            ['invoice_discount_type' => $invoiceDiscountType, 'invoice_discount_value' => $invoiceDiscountValue]
        );

        $isCompleted = $validated['status'] === 'COMPLETED';
        $branchId = \App\Support\BranchScope::writableBranchId($request, session('current_branch_id') ? (int) session('current_branch_id') : null);

        // A branch-restricted user with no working location would create an
        // unattributed company-level (NULL branch) sale they cannot even see.
        if (!$branchId && \App\Support\BranchScope::accessibleIds() !== null) {
            return response()->json([
                'message' => __('Select a branch before creating a sale.'),
                'branch_required' => true,
            ], 422);
        }

        // For COMPLETED sales from POS, attach the active register.
        // Offline replays carry the register that was open when the sale
        // physically happened — it may be closed by now; the drawer linkage
        // still keeps the cash on the right Z-report. The register must
        // belong to the syncing user at the sale's branch.
        $registerId = null;
        $registerPaymentAccountId = null;
        $offlineRegister = null;
        if ($isCompleted && $offlineSync && ! empty($validated['register_id'])) {
            $offlineRegister = PosRegister::where('id', (int) $validated['register_id'])
                ->where('company_id', \App\Support\BranchScope::companyId())
                ->where('branch_id', $branchId)
                ->where('user_id', Auth::id())
                ->first();
            if (! $offlineRegister) {
                return response()->json([
                    'message' => __('The register this offline sale was taken on is not valid for this user and branch.'),
                    'offline_register_invalid' => true,
                ], 422);
            }
            $registerId = $offlineRegister->id;
            $registerPaymentAccountId = $offlineRegister->payment_account_id;
        }
        if ($isCompleted && ! $registerId) {
            $activeRegister = PosRegister::getActiveForUser();
            if ($activeRegister) {
                $registerId = $activeRegister->id;
                $registerPaymentAccountId = $activeRegister->payment_account_id;
            }
        }

        // Cash must move through an open drawer — without one, the payment
        // would be invisible to every Z-report (sale_payments has no
        // register column; reconciliation joins via sale.register_id).
        // Offline replays naming a verified register are exempt — the drawer
        // was open when the cash was taken.
        if ($isCompleted
            && ! $offlineRegister
            && ($validated['payment']['enabled'] ?? false)
            && (float) ($validated['payment']['amount'] ?? 0) > 0
            && in_array($validated['payment']['method'] ?? '', PosRegister::CASH_METHODS, true)) {
            PosRegister::assertDrawerForCash($validated['payment']['method']);
        }

        // Pre-validate stock availability for COMPLETED sales. Drafts reserve
        // nothing, but a structurally invalid batch id (other product/branch)
        // is corrupt either way — complete()/update() would reject or silently
        // clear it, so refuse it up front.
        foreach ($validated['items'] as $item) {
            $product = Product::find($item['product_id']);
            if (!$product->track_stock) {
                continue;
            }

            $qty = (float) $item['quantity'];

            if (!empty($item['batch_id'])) {
                $batch = ProductBatch::find($item['batch_id']);
                // A batch id only proves a batch exists — it must belong
                // to this item's product, or stock is drained from the
                // wrong product's batch while this product's master
                // stock still decrements.
                if ($batch && (int) $batch->product_id !== (int) $item['product_id']) {
                    return response()->json([
                        'message' => __('Batch :p1 does not belong to product :p2.', ['p1' => $batch->batch_number, 'p2' => $product->name]),
                    ], 422);
                }
                if ($batch && (int) ($batch->branch_id ?? 0) !== (int) ($branchId ?? 0)) {
                    return response()->json([
                        'message' => __('Batch :p1 for product :p2 belongs to a different branch.', ['p1' => $batch->batch_number, 'p2' => $product->name]),
                    ], 422);
                }
                if ($isCompleted) {
                    // Hard expiry stop — expired stock never leaves the
                    // building. Kept hard under offline sync too: posting a
                    // sale that drew an expired batch is a compliance
                    // violation, not an availability issue.
                    if ($batch && BatchExpiryPolicy::isExpired($batch)) {
                        return response()->json([
                            'message' => "Batch {$batch->batch_number} for product {$product->name} expired on {$batch->expiry_date->format('Y-m-d')}. Expired stock cannot be sold.",
                        ], 422);
                    }
                    if (!$batch || (float) $batch->current_quantity < $qty) {
                        if ($offlineSync) {
                            $offlineWarn("Insufficient stock in batch {$batch?->batch_number} for {$product->name} (sold offline).");
                        } else {
                            return response()->json([
                                'message' => "Insufficient stock in batch {$batch?->batch_number} for product {$product->name}. Available: {$batch?->current_quantity}, Requested: {$qty}",
                            ], 422);
                        }
                    }
                }
            } elseif ($isCompleted) {
                $masterStock = MasterProductStock::getOrCreateForProduct($item['product_id'], $branchId);
                if ((float) $masterStock->available_quantity < $qty) {
                    if ($offlineSync) {
                        $offlineWarn("Insufficient stock for {$product->name} (sold offline).");
                    } else {
                        return response()->json([
                            'message' => __('Insufficient stock for product :p1. Available: :p2, Requested: :p3', ['p1' => $product->name, 'p2' => $masterStock->available_quantity, 'p3' => $qty]),
                        ], 422);
                    }
                }
                if (! $offlineSync) {
                    BatchExpiryPolicy::assertNotOnlyExpiredStock($product, $branchId, $qty);
                }
            }
        }

        $pricingResult = null;
        if (app()->bound('loyalty.pricing')) {
            try {
                $promoService = app(\Modules\LoyaltyPromotions\Services\PromotionService::class);
                $companyId = \App\Support\BranchScope::companyId();
                $activePromos = $promoService->getActivePromotions($companyId, $branchId, 'pos');
                $loyaltyProgram = \Modules\LoyaltyPromotions\Models\LpLoyaltyProgram::withoutGlobalScopes()
                    ->where('company_id', $companyId)->first()?->toArray() ?? [];

                $customerAccount = null;
                if (! empty($validated['customer_id'])) {
                    $acct = \Modules\LoyaltyPromotions\Models\LpLoyaltyAccount::withoutGlobalScopes()
                        ->where('company_id', $companyId)
                        ->where('customer_id', $validated['customer_id'])
                        ->first();
                    if ($acct) {
                        $customerAccount = [
                            'id' => (int) $validated['customer_id'],
                            'tier_id' => $acct->tier_id,
                            'tier_multiplier' => (float) ($acct->tier?->earn_multiplier ?? 1.0),
                            'current_balance' => (int) $acct->current_balance,
                        ];
                    }
                }

                $cartInput = array_map(function ($it, $idx) use ($itemTaxRates) {
                    $prod = Product::find($it['product_id']);
                    $tax = $itemTaxRates[$idx] ?? TaxResolver::forItem($prod);
                    return [
                        'id' => $idx + 1,
                        'product_id' => (int) $it['product_id'],
                        'category_id' => $prod?->category_id ? (int) $prod->category_id : null,
                        'sku' => (string) ($prod?->sku ?? ''),
                        'quantity' => (float) $it['quantity'],
                        'unit_price' => (float) $it['unit_price'],
                        'cost_price' => $prod?->cost_price !== null ? (float) $prod->cost_price : null,
                        'tax_rate' => (float) ($tax['rate'] ?? 0),
                        'tax_type' => $tax['tax_type'] ?? 'exclusive',
                        'manual_discount_type' => $it['discount_type'] ?? 'NONE',
                        'manual_discount_value' => (float) ($it['discount_value'] ?? 0),
                    ];
                }, $validated['items'], array_keys($validated['items']));

                $companyPrecision = (int) (\App\Models\Company::withoutGlobalScopes()->where('id', $companyId)->value('default_currency_precision') ?? 2);

                // Offline replays get a stricter redemption ceiling — the
                // till couldn't verify the live balance while disconnected,
                // so the program's offline cap bounds what's honoured at
                // sync. Excess is flagged via lp_offline_audits downstream.
                $pointsToRedeem = (int) ($validated['points_to_redeem'] ?? 0);
                $offlineCap = isset($loyaltyProgram['offline_max_points']) ? (int) $loyaltyProgram['offline_max_points'] : null;
                if ($offlineSync && $offlineCap !== null && $offlineCap > 0) {
                    $pointsToRedeem = min($pointsToRedeem, $offlineCap);
                }

                $pricingResult = app('loyalty.pricing')->price(
                    cart: $cartInput,
                    customer: $customerAccount,
                    now: $validated['sale_date'] ?? now(),
                    activePromotions: $activePromos,
                    enteredCodes: (array) ($validated['promo_codes'] ?? []),
                    pointsToRedeem: $pointsToRedeem,
                    loyaltyProgram: $loyaltyProgram,
                    precision: $companyPrecision,
                    branchId: $branchId,
                    channel: 'pos'
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Loyalty pricing failed: ' . $e->getMessage());
            }
        }

        $sale = Idempotent::run($request, Sale::class, fn () => DB::transaction(function () use ($request, $validated, $branchId, $isCompleted, $invoiceDiscountType, $invoiceDiscountValue, $orderTaxRateModel, $itemTaxRates, $shippingCharges, $registerId, $registerPaymentAccountId, $offlineSync, $offlineRef, $occurredAt, $offlineWarn, $pricingResult) {
            // Mint inside the transaction — a failed sale never burns a
            // sequence slot (the counter rolls back with the txn).
            $invoiceNo = $isCompleted ? Sale::generateInvoiceNo() : Sale::generateDraftNo();

            $grossSubtotal = 0;
            $discountTotal = 0;
            $netSubtotal = 0;
            $taxTotal = 0;
            $grandTotal = 0;

            $sale = Sale::create([
                ...Idempotent::attribute($request),
                'invoice_no' => $invoiceNo,
                'branch_id' => $branchId,
                'customer_id' => $validated['customer_id'] ?? null,
                'sales_person_id' => $validated['sales_person_id'] ?? null,
                'sale_date' => $validated['sale_date'],
                'due_date' => $validated['due_date'] ?? null,
                'price_type' => $validated['price_type'] ?? 'retail',
                'status' => $validated['status'],
                'notes' => $validated['notes'] ?? null,
                'invoice_discount_type' => $invoiceDiscountType,
                'invoice_discount_value' => $invoiceDiscountValue,
                'order_tax_rate' => $orderTaxRateModel ? $orderTaxRateModel->effectiveRate() : 0,
                'order_tax_rate_id' => $orderTaxRateModel?->id,
                'shipping_address' => $validated['shipping_address'] ?? null,
                'shipping_charges' => $shippingCharges,
                'shipping_status' => $validated['shipping_status'] ?? 'PENDING',
                'delivered_to' => $validated['delivered_to'] ?? null,
                'delivery_person' => $validated['delivery_person'] ?? null,
                'shipping_document' => $validated['shipping_document'] ?? null,
                'register_id' => $registerId,
                'source' => $offlineSync ? 'pos_offline' : null,
                'offline_ref' => $offlineRef,
                'occurred_at' => $occurredAt,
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

                // Tax is resolved from the product's configured rate (or a
                // permission-gated per-line override) — the request's tax_rate
                // value is never trusted.
                $product = Product::find($item['product_id']);
                $tax = $itemTaxRates[$i] ?? TaxResolver::forItem($product);
                $line = TaxResolver::computeLine($grossBase - $discountAmount, $tax['rate'], $tax['tax_type']);
                $netBase = $line['net_base'];
                $taxAmount = $line['tax_amount'];
                $lineTotal = $line['line_total'];

                // Get unit_cost from the product's weighted average cost.
                // Falls back to cost_price if WAC hasn't been calculated yet (is 0).
                $wac = (float) ($product?->weighted_average_cost ?? 0);
                $unitCost = $wac > 0 ? $wac : (float) ($product?->cost_price ?? 0);

                // FEFO auto-consume: a lot- or expiry-tracked product sold
                // without an explicit batch drains the earliest-expiring
                // sellable batches at this location (multi-batch split —
                // the first batch stamps the line, same convention as
                // quotation/proforma convert).
                $itemBatchId = $item['batch_id'] ?? null;
                $fefoRemaining = 0.0;
                $batchSplits = [];
                if (! $itemBatchId && $isCompleted && $product && $product->track_stock
                    && ($product->lot_batch_tracking || $product->expiry_tracking)) {
                    $fefoRemaining = $qty;
                    foreach (BatchExpiryPolicy::scopeSellable(
                        ProductBatch::where('product_id', $product->id)
                            ->where('current_quantity', '>', 0)
                            ->when($branchId !== null,
                                fn ($q) => $q->where('branch_id', $branchId),
                                fn ($q) => $q->whereNull('branch_id'))
                    )
                        ->orderByRaw('expiry_date IS NULL')
                        ->orderBy('expiry_date', 'asc')
                        ->get() as $fefo) {
                        if ($fefoRemaining <= 0) {
                            break;
                        }
                        $take = min((float) $fefo->current_quantity, $fefoRemaining);
                        if ($take <= 0 || ! $fefo->subtractQuantityIfAvailable($take)) {
                            // Raced with another checkout — take what's left.
                            $fefo->refresh();
                            $take = min((float) $fefo->current_quantity, $fefoRemaining);
                            if ($take <= 0 || ! $fefo->subtractQuantityIfAvailable($take)) {
                                continue;
                            }
                        }
                        $itemBatchId = $itemBatchId ?? $fefo->id;
                        $batchSplits[] = ['batch_id' => $fefo->id, 'quantity' => $take, 'batch_number' => $fefo->batch_number];
                        $fefoRemaining -= $take;
                    }
                }

                $itemPromoDisc = (float) ($pricingResult['lines'][$i]['line_promo_discount'] ?? 0);
                $itemAllocatedOrderDisc = (float) (($pricingResult['lines'][$i]['allocated_order_discount'] ?? 0)
                    + ($pricingResult['lines'][$i]['allocated_loyalty_discount'] ?? 0));

                if ($pricingResult) {
                    $discountAmount = (float) (($pricingResult['lines'][$i]['manual_discount_amount'] ?? 0) + $itemPromoDisc);
                    $netBase = (float) ($pricingResult['lines'][$i]['net_base'] ?? $netBase);
                    $taxAmount = (float) ($pricingResult['lines'][$i]['tax_amount'] ?? $taxAmount);
                    $lineTotal = (float) ($pricingResult['lines'][$i]['line_total'] ?? $lineTotal);
                }

                $saleItem = SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $item['product_id'],
                    'batch_id' => $itemBatchId,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'unit_cost' => $unitCost,
                    'discount_type' => $item['discount_type'],
                    'discount_value' => $item['discount_value'],
                    'discount_amount' => $discountAmount,
                    'promotion_discount_amount' => $itemPromoDisc,
                    'allocated_order_discount' => $itemAllocatedOrderDisc,
                    'tax_rate' => $tax['rate'],
                    'tax_rate_id' => $tax['tax_rate_id'],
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

                // Stock deduction for COMPLETED sales
                if ($isCompleted) {
                    if (!$product || !$product->track_stock) {
                        continue;
                    }

                    $batchId = $itemBatchId;
                    $batch = null;

                    // Deduct from batch — atomic guarded decrement: a
                    // concurrent checkout that took the last units gets 0
                    // rows affected and the whole sale rolls back to a 422.
                    if ($batchId) {
                        $batch = ProductBatch::find($batchId);
                        // Defend the atomic path too — never deduct a batch
                        // that belongs to another product.
                        if ($batch && (int) $batch->product_id !== (int) $item['product_id']) {
                            throw new HttpResponseException(response()->json([
                                'message' => __('Batch :p1 does not belong to product :p2.', ['p1' => $batch->batch_number, 'p2' => $product->name]),
                            ], 422));
                        }
                        BatchExpiryPolicy::assertSellable($batch, $product);
                        if ($item['batch_id'] ?? null) {
                            // Explicitly chosen batch — deduct the whole line.
                            if (! $batch || ! $batch->subtractQuantityIfAvailable($qty)) {
                                if ($offlineSync && $batch) {
                                    // The sale physically happened offline —
                                    // post the draw anyway (balance may go
                                    // negative) and flag it for review.
                                    $batch->subtractQuantityUnchecked($qty);
                                    $offlineWarn("Oversold batch {$batch->batch_number} for {$product->name} (offline sale).");
                                } else {
                                    throw new HttpResponseException(response()->json([
                                        'message' => __('Insufficient stock in batch :p1 for product :p2. Available: ', ['p1' => $batch?->batch_number, 'p2' => $product->name]).($batch ? (float) $batch->fresh()->current_quantity : 0).", Requested: {$qty}",
                                    ], 422));
                                }
                            }
                            $batchSplits = [['batch_id' => $batchId, 'quantity' => $qty, 'batch_number' => $batch->batch_number]];
                        } elseif ($fefoRemaining > 0) {
                            // FEFO consumed what sellable batches had — the
                            // uncovered remainder may only exist as expired
                            // stock; refuse rather than sell it. Offline
                            // replays post anyway — expired batches are
                            // never drawn, the master just goes negative.
                            if ($offlineSync) {
                                $offlineWarn("Oversold {$product->name} — sellable stock exhausted offline.");
                            } else {
                                BatchExpiryPolicy::assertNotOnlyExpiredStock($product, $branchId, $fefoRemaining);
                            }
                        }
                    } else {
                        if (! $offlineSync) {
                            BatchExpiryPolicy::assertNotOnlyExpiredStock($product, $branchId, $qty);
                        }
                    }

                    // Per-batch attribution — which lots actually supplied
                    // this line (drives pro-rata returns + reversals).
                    if ($batchSplits) {
                        SaleItemBatch::recordFor($saleItem, $batchSplits);
                    }

                    // Deduct from master stock — same atomic guard. Offline
                    // replays force the deduction through (negative allowed)
                    // so the inventory truth reflects the physical sale.
                    $masterStock = MasterProductStock::getOrCreateForProduct($item['product_id'], $branchId);
                    if (! $masterStock->subtractQuantityIfAvailable($qty)) {
                        if ($offlineSync) {
                            $masterStock->subtractQuantityUnchecked($qty);
                            $offlineWarn("Stock went negative for {$product->name} (offline oversell).");
                        } else {
                            throw new HttpResponseException(response()->json([
                                'message' => __('Insufficient stock for product :p1. Available: ', ['p1' => $product->name]).(float) $masterStock->fresh()->available_quantity.", Requested: {$qty}",
                            ], 422));
                        }
                    }
                    // Log stock movement — one row per consumed portion so
                    // a multi-lot line attributes each draw to its lot
                    // instead of stamping everything onto the first batch.
                    $customer = $validated['customer_id'] ? Customer::find($validated['customer_id']) : null;
                    foreach (SaleItemBatch::movementPayloads($batchSplits, $qty, (float) $masterStock->quantity, [
                        'product_id' => $item['product_id'],
                        'branch_id' => $branchId,
                        'movement_type' => 'POS_SALE',
                        'reference_no' => $invoiceNo,
                        'reference_type' => 'SALE',
                        'party_name' => $customer?->name ?? 'Walk-in Customer',
                        'unit_cost' => $unitCost,
                        'notes' => "Sale: {$invoiceNo}",
                    ]) as $movementPayload) {
                        StockMovement::log($movementPayload);
                    }
                }
            }

            // Apply invoice-level discount on the line-item grand total.
            // Engine promos/points are already inside $grandTotal via the
            // per-line totals — invoice_discount_amount stays the MANUAL
            // discount only (promo/loyalty have their own sale columns).
            $invoiceDiscountAmount = $this->calculateDiscountAmount($grandTotal, $invoiceDiscountType, $invoiceDiscountValue);
            $afterInvoiceDiscount = max(0.0, $grandTotal - $invoiceDiscountAmount);

            // Order tax resolved from the chosen rate object (additive only).
            $orderTax = TaxResolver::computeOrderTax($afterInvoiceDiscount, $orderTaxRateModel);
            $orderTaxAmount = $orderTax['order_tax_amount'];

            // Final grand total = line total - invoice discount + order tax + shipping
            $finalGrandTotal = $afterInvoiceDiscount + $orderTaxAmount + $shippingCharges;

            // Handle payment — the amount applied to the sale is capped at the
            // grand total; any excess cash tendered is recorded as change given.
            $amountPaid = 0;
            $paymentEnabled = $validated['payment']['enabled'] ?? false;
            $paymentAmount = $paymentEnabled ? (float) ($validated['payment']['amount'] ?? 0) : 0;
            $paymentMethod = $validated['payment']['method'] ?? null;

            if ($paymentEnabled && $paymentAmount > 0 && $isCompleted) {
                if (!in_array($paymentMethod, ['CASH', 'CASH_UNLINKED'], true) && $paymentAmount > $finalGrandTotal + 0.0001) {
                    throw new HttpResponseException(response()->json([
                        'message' => __('Overpayment is only allowed for cash sales.'),
                    ], 422));
                }

                $appliedAmount = min($paymentAmount, $finalGrandTotal);
                $changeGiven = round($paymentAmount - $appliedAmount, 4);

                $createdPayment = SalePayment::create([
                    'payment_no' => SalePayment::generatePaymentNo(),
                    'sale_id' => $sale->id,
                    'payment_date' => $validated['payment']['date'],
                    'amount' => $appliedAmount,
                    'tendered_amount' => $paymentAmount,
                    'change_given' => $changeGiven,
                    'payment_method' => $paymentMethod,
                    'payment_account_id' => $paymentMethod === 'STORE_CREDIT'
                        ? null
                        : ($validated['payment']['payment_account_id']
                            ?? ($paymentMethod === 'CASH' ? $registerPaymentAccountId : null)),
                    'reference_no' => $validated['payment']['reference_no'] ?? null,
                    'notes' => $validated['payment']['notes'] ?? null,
                    'created_by' => Auth::id(),
                    'collected_by' => Auth::id(),
                ]);

                // Store credit redemption debits the customer's held
                // balance — insufficient credit aborts the whole checkout.
                if ($paymentMethod === 'STORE_CREDIT' && $appliedAmount > 0) {
                    app(\App\Services\POSbot\CustomerCreditService::class)->redeem(
                        $sale->customer,
                        $appliedAmount,
                        'sale_payment',
                        $createdPayment->id,
                        "Store credit redeemed on {$invoiceNo}",
                        $sale->branch_id
                    );
                }

                $amountPaid = $appliedAmount;
            }

            $balanceDue = round(max(0, $finalGrandTotal - $amountPaid), 4);
            $paymentStatus = $amountPaid <= 0 ? 'UNPAID' : ($amountPaid >= $finalGrandTotal ? 'PAID' : 'PARTIALLY_PAID');

            // A completed sale carrying a due extends credit — enforce the
            // customer's ceiling under a row lock so concurrent checkouts
            // can't both pass against the same available credit.
            if ($isCompleted) {
                CreditPolicy::assertCanExtend($sale->customer_id, $balanceDue, $sale->id);
            }

            $sale->update([
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'invoice_discount_amount' => $invoiceDiscountAmount,
                'loyalty_points_earned' => $pricingResult ? (int) ($pricingResult['loyalty']['points_to_earn'] ?? 0) : 0,
                'loyalty_points_redeemed' => $pricingResult ? (int) ($pricingResult['loyalty']['points_redeemed'] ?? 0) : 0,
                'loyalty_discount_amount' => $pricingResult ? (float) ($pricingResult['loyalty']['redemption_discount'] ?? 0) : 0,
                'promotions_discount_amount' => $pricingResult ? (float) ($pricingResult['totals']['promo_discount_total'] ?? 0) : 0,
                'net_subtotal' => $netSubtotal,
                'tax_total' => $taxTotal,
                'order_tax_amount' => $orderTaxAmount,
                'grand_total' => $finalGrandTotal,
                'amount_paid' => $amountPaid,
                'balance_due' => $balanceDue,
                'payment_status' => $paymentStatus,
            ]);

            if ($isCompleted) {
                if ($pricingResult && ! empty($pricingResult['applied_promotions']) && class_exists(\Modules\LoyaltyPromotions\Services\PromotionService::class)) {
                    app(\Modules\LoyaltyPromotions\Services\PromotionService::class)
                        ->recordPromotionRedemptions($sale, $pricingResult['applied_promotions']);
                }
                if ($pricingResult && app()->bound('loyalty.service')) {
                    app('loyalty.service')->commitSale(
                        $sale,
                        $pricingResult,
                        $request->input('device_id'),
                        $request->header('X-Client-Request-Id')
                    );
                }
                app(AccountingPoster::class)->postSale($sale->fresh());
                app(\App\Support\NotificationDispatcher::class)->trigger('new_sale', $sale->fresh());
            }

            // Audit inside the transaction — a rolled-back sale leaves no
            // audit row, and a failed audit write rolls the sale back too.
            if ($sale->wasRecentlyCreated) {
                $this->logAudit('created', $sale, null, $sale->fresh()->getAttributes());
                if ($offlineSync) {
                    $this->logAudit('offline_sync', $sale, null, [
                        'offline_ref' => $offlineRef,
                        'occurred_at' => $occurredAt,
                        'warnings' => $request->attributes->get('offline_warnings', []),
                    ]);
                }
            }

            return $sale;
        }));

        // A concurrent duplicate that lost the unique-index race comes back
        // as the winner's row — it was not created by this request.
        if (! $sale->wasRecentlyCreated) {
            return $this->storeResponse($sale, true);
        }

        return $this->storeResponse($sale, false);
    }

    private function storeResponse(Sale $sale, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => __('Sale created successfully'),
            'replayed' => $replayed,
            'data' => $sale->load(['customer:id,name,code,phone,credit_balance', 'items.product:id,name,sku', 'payments', 'salesPerson:id,name']),
        ], 201);
    }

    public function show(Request $request, Sale $sale): JsonResponse
    {
        return response()->json([
            'data' => $this->loadSaleForResponse($sale, $request->boolean('for_edit')),
        ]);
    }

    public function update(Request $request, Sale $sale): JsonResponse
    {
        if (!in_array($sale->status, ['DRAFT', 'COMPLETED', 'PARTIALLY_RETURNED'], true)) {
            return response()->json([
                'message' => __('Only draft or completed sales can be edited.'),
            ], 422);
        }

        // Rewriting a completed sale mutates a paid invoice — a separate,
        // stronger permission than ordinary draft editing.
        if (in_array($sale->status, ['COMPLETED', 'PARTIALLY_RETURNED'], true) && ! Auth::user()?->hasPermission('sales.edit_completed')) {
            return response()->json([
                'message' => __('Editing a completed sale requires the sales.edit_completed permission.'),
            ], 403);
        }

        $validated = $request->validate([
            'customer_id' => ['nullable', \App\Support\TenantRule::existsForBranch('customers')],
            'sales_person_id' => ['nullable', \App\Support\TenantRule::companyUser()],
            'sale_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:sale_date'],
            'price_type' => ['nullable', 'in:retail,wholesale'],
            'status' => ['required', 'in:DRAFT,COMPLETED'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['nullable', 'integer', 'min:1'],
            'items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'items.*.batch_id' => ['nullable', \App\Support\TenantRule::exists('product_batches')],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['required', 'in:NONE,FIXED,PERCENTAGE'],
            'items.*.discount_value' => ['required', 'numeric', 'min:0'],
            // tax_rate is a legacy client field — accepted for compat but
            // never trusted; the applied rate is resolved from tax_rates.
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
            'invoice_discount_type' => ['nullable', 'in:NONE,FIXED,PERCENTAGE'],
            'invoice_discount_value' => ['nullable', 'numeric', 'min:0'],
            'order_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'order_tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
            'shipping_address' => ['nullable', 'string', 'max:500'],
            'shipping_charges' => ['nullable', 'numeric', 'min:0'],
            'shipping_status' => ['nullable', 'in:PENDING,IN_TRANSIT,DELIVERED,CANCELLED'],
            'delivered_to' => ['nullable', 'string', 'max:255'],
            'delivery_person' => ['nullable', 'string', 'max:255'],
            'shipping_document' => ['nullable', 'string', 'max:255'],
            'payment' => ['nullable', 'array', 'max:50'],
            'payment.enabled' => ['nullable', 'boolean'],
            'payment.method' => ['nullable', 'required_if:payment.enabled,true', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED,STORE_CREDIT'],
            'payment.payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule()],
            'payment.reference_no' => ['nullable', 'string', 'max:255'],
            'payment.amount' => ['nullable', 'required_if:payment.enabled,true', 'numeric', 'min:0'],
            'payment.date' => ['nullable', 'required_if:payment.enabled,true', 'date'],
            'payment.notes' => ['nullable', 'string', 'max:2000'],
            // A completed-sale rewrite must carry a reason — it lands in the
            // dedicated completed_sale_edited audit row and notification.
            'edit_reason' => in_array($sale->status, Sale::LIVE_STATUSES, true)
                ? ['required', 'string', 'min:3', 'max:1000']
                : ['nullable', 'string', 'max:1000'],
        ]);

        // Return lines are referenced by sales_return_items.original_sale_item_id.
        // Dropping a returned line orphans the link; shrinking one below what's
        // already back inflates returnable math. Unreturned lines stay editable.
        $returnedQuantities = SalesReturnItem::query()
            ->selectRaw('original_sale_item_id, SUM(quantity) as returned_qty')
            ->whereHas('salesReturn', fn ($q) => $q->where('status', 'COMPLETED'))
            ->whereIn('original_sale_item_id', $sale->items()->pluck('id'))
            ->groupBy('original_sale_item_id')
            ->pluck('returned_qty', 'original_sale_item_id');

        if ($returnedQuantities->isNotEmpty()) {
            $submittedById = collect($validated['items'])->keyBy('id');
            foreach ($returnedQuantities as $itemId => $returnedQty) {
                $submitted = $submittedById->get($itemId);
                if ($submitted === null) {
                    return response()->json([
                        'message' => __('Lines with recorded returns cannot be removed. Cancel the returns first.'),
                    ], 422);
                }
                if ((float) $submitted['quantity'] < (float) $returnedQty - 0.0001) {
                    return response()->json([
                        'message' => __('A line\'s quantity cannot be reduced below its already-returned quantity (:p1).', ['p1' => $returnedQty]),
                    ], 422);
                }
            }
        }

        // Same anti-spoofing gate as store(): non-managers can only
        // attribute a sale to themselves.
        if (! empty($validated['sales_person_id'])
            && (int) $validated['sales_person_id'] !== (int) Auth::id()
            && ! Auth::user()->hasPermission('sales.manage')) {
            return response()->json([
                'message' => __('Attributing a sale to another salesperson requires the sales.manage permission.'),
            ], 403);
        }

        // Store credit settles from the customer's held balance — a walk-in
        // has none to redeem.
        if (($validated['payment']['method'] ?? null) === 'STORE_CREDIT'
            && ! ($validated['customer_id'] ?? $sale->customer_id)) {
            return response()->json([
                'message' => __('Store credit payments require a named customer on the sale.'),
            ], 422);
        }

        \App\Support\BackdatePolicy::assert($validated['sale_date'], 'sale date');
        \App\Support\BackdatePolicy::assert($validated['payment']['date'] ?? null, 'payment date');

        $invoiceDiscountType = $validated['invoice_discount_type'] ?? 'NONE';
        $invoiceDiscountValue = (float) ($validated['invoice_discount_value'] ?? 0);
        $shippingCharges = (float) ($validated['shipping_charges'] ?? 0);
        $branchId = $sale->branch_id ?: session('current_branch_id');
        $wasCompleted = in_array($sale->status, Sale::LIVE_STATUSES, true);
        $willBeCompleted = $validated['status'] === 'COMPLETED';
        $oldValues = $sale->getAttributes();

        // An explicit branch choice re-locates a DRAFT sale (stock is only
        // deducted on completion). Completed sales are pinned — their stock
        // movements already happened at the original branch.
        if ($request->has('branch_id')) {
            $requestedBranchId = \App\Support\BranchScope::writableBranchId($request, $sale->branch_id);
            if ($wasCompleted && $requestedBranchId !== $sale->branch_id) {
                return response()->json([
                    'message' => __('Cannot change the branch of a completed sale.'),
                ], 422);
            }
            $branchId = $requestedBranchId;
        }

        if ($wasCompleted && !$willBeCompleted) {
            return response()->json([
                'message' => __('Completed sales must remain completed when edited.'),
            ], 422);
        }

        $sale->loadMissing(['items.batch:id,batch_number', 'items.product:id,name,track_stock,cost_price', 'payments']);

        $existingItemsById = $sale->items->keyBy('id');
        $submittedItemIds = collect($validated['items'])
            ->pluck('id')
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->values();

        $invalidItemId = $submittedItemIds->first(fn ($id) => !$existingItemsById->has($id));
        if ($invalidItemId) {
            return response()->json([
                'message' => __('One or more sale items do not belong to this sale.'),
            ], 422);
        }

        // Products already on the document are grandfathered — a correction
        // to a sale whose product was deactivated after creation must not
        // be stranded. Newly introduced inactive products are refused.
        \App\Support\TenantRule::assertActive(
            'products',
            array_column($validated['items'], 'product_id'),
            $sale->items->pluck('product_id')->all()
        );

        [$existingMovementMap, $existingMovementIds] = $this->mapSaleItemsToMovements($sale);

        // Resolve per-line tax AFTER the ownership check — existing items keep
        // their stored rate unless the request explicitly swaps it, and swaps
        // require sales.tax_override.
        [$itemTaxes, $orderTaxRateModel] = $this->resolveTaxOverrides($validated, $sale);

        // Same price/discount authority as store() — lines already on the
        // sale whose price and discount are untouched are exempt, so a
        // cashier correcting a quantity can't re-trigger a manager's price.
        \App\Support\PricingPolicy::assert(
            $validated['items'],
            $validated['price_type'] ?? ($sale->price_type ?? 'retail'),
            $existingItemsById,
            Auth::user(),
            ['invoice_discount_type' => $invoiceDiscountType, 'invoice_discount_value' => $invoiceDiscountValue]
        );

        $existingProductQuantities = [];
        $existingBatchQuantities = [];
        if ($wasCompleted) {
            foreach ($sale->items as $existingItem) {
                $qty = (float) $existingItem->quantity;
                $existingProductQuantities[$existingItem->product_id] = ($existingProductQuantities[$existingItem->product_id] ?? 0) + $qty;
                if ($existingItem->batchSplits->isNotEmpty()) {
                    // Restored units land per-lot — credit each split batch
                    // in the availability pre-check, not just batch_id.
                    foreach ($existingItem->batchSplits as $split) {
                        $existingBatchQuantities[$split->batch_id] =
                            ($existingBatchQuantities[$split->batch_id] ?? 0) + (float) $split->quantity;
                    }
                } elseif ($existingItem->batch_id) {
                    $existingBatchQuantities[$existingItem->batch_id] = ($existingBatchQuantities[$existingItem->batch_id] ?? 0) + $qty;
                }
            }
        }

        $lineGrandTotal = 0;
        foreach ($validated['items'] as $i => $item) {
            $qty = (float) $item['quantity'];
            $unitPrice = (float) $item['unit_price'];
            $grossBase = $qty * $unitPrice;
            $discountAmount = $this->calculateDiscountAmount($grossBase, $item['discount_type'], (float) $item['discount_value']);
            $line = TaxResolver::computeLine($grossBase - $discountAmount, $itemTaxes[$i]['rate'], $itemTaxes[$i]['tax_type']);
            $lineGrandTotal += $line['line_total'];
        }

        $invoiceDiscountAmount = $this->calculateDiscountAmount($lineGrandTotal, $invoiceDiscountType, $invoiceDiscountValue);
        $afterInvoiceDiscount = $lineGrandTotal - $invoiceDiscountAmount;
        $orderTax = TaxResolver::computeOrderTax($afterInvoiceDiscount, $orderTaxRateModel);
        $orderTaxAmount = $orderTax['order_tax_amount'];
        $finalGrandTotal = $afterInvoiceDiscount + $orderTaxAmount + $shippingCharges;

        $paymentEnabled = (bool) ($validated['payment']['enabled'] ?? false);
        $paymentAmount = ($paymentEnabled && $willBeCompleted) ? (float) ($validated['payment']['amount'] ?? 0) : 0;
        $existingPaymentsTotal = (float) $sale->payments->sum('amount');

        if ($wasCompleted && $paymentAmount > 0) {
            return response()->json([
                'message' => __('Use the payment action to record payments for completed sales.'),
            ], 422);
        }

        if ($willBeCompleted) {
            foreach ($validated['items'] as $item) {
                $product = Product::find($item['product_id']);
                if (!$product->track_stock) {
                    continue;
                }

                $qty = (float) $item['quantity'];

                if (!empty($item['batch_id'])) {
                    $batch = ProductBatch::find($item['batch_id']);
                    // A batch id only proves a batch exists — it must belong
                    // to this item's product, or stock is drained from the
                    // wrong product's batch.
                    if ($batch && (int) $batch->product_id !== (int) $item['product_id']) {
                        return response()->json([
                            'message' => __('Batch :p1 does not belong to product :p2.', ['p1' => $batch->batch_number, 'p2' => $product->name]),
                        ], 422);
                    }
                    // The batch must live at the sale's branch — a draft can be
                    // re-located before completion, so a foreign batch would
                    // deduct from the wrong location's stock.
                    if ($batch && (int) ($batch->branch_id ?? 0) !== (int) ($branchId ?? 0)) {
                        return response()->json([
                            'message' => __('Batch :p1 is not available at the selected branch. Re-select the batch.', ['p1' => $batch->batch_number]),
                        ], 422);
                    }
                    // Hard expiry stop — a batch already on this sale is
                    // restored then re-deducted (net zero bookkeeping), so the
                    // stop only applies to batches newly introduced here.
                    if ($batch && ! isset($existingBatchQuantities[$item['batch_id']]) && BatchExpiryPolicy::isExpired($batch)) {
                        return response()->json([
                            'message' => "Batch {$batch->batch_number} for product {$product->name} expired on {$batch->expiry_date->format('Y-m-d')}. Expired stock cannot be sold.",
                        ], 422);
                    }
                    $availableQty = (float) ($batch?->current_quantity ?? 0) + (float) ($existingBatchQuantities[$item['batch_id']] ?? 0);
                    if (!$batch || $availableQty < $qty) {
                        return response()->json([
                            'message' => "Insufficient stock in batch {$batch?->batch_number} for product {$product->name}. Available: {$availableQty}, Requested: {$qty}",
                        ], 422);
                    }
                } else {
                    $masterStock = MasterProductStock::getOrCreateForProduct($item['product_id'], $branchId);
                    $availableQty = (float) $masterStock->available_quantity + (float) ($existingProductQuantities[$item['product_id']] ?? 0);
                    if ($availableQty < $qty) {
                        return response()->json([
                            'message' => __('Insufficient stock for product :p1. Available: :p2, Requested: :p3', ['p1' => $product->name, 'p2' => $availableQty, 'p3' => $qty]),
                        ], 422);
                    }
                }
            }
        }

        $paymentMethod = $validated['payment']['method'] ?? null;
        $projectedPaid = $existingPaymentsTotal + (!$wasCompleted && $paymentAmount > 0 ? $paymentAmount : 0);
        if ($willBeCompleted && $existingPaymentsTotal > $finalGrandTotal + 0.0001) {
            return response()->json([
                'message' => __('The updated sale total cannot be less than the payments already recorded for this sale.'),
            ], 422);
        }

        if ($willBeCompleted && !$wasCompleted && !in_array($paymentMethod, ['CASH', 'CASH_UNLINKED'], true) && $projectedPaid > $finalGrandTotal + 0.0001) {
            return response()->json([
                'message' => __('Overpayment is only allowed for cash sales.'),
            ], 422);
        }

        // Cash collected at completion must land in an open drawer — same
        // guard as store(), otherwise the payment reconciles nowhere.
        $activeRegister = null;
        if ($willBeCompleted) {
            $activeRegister = PosRegister::getActiveForUser();
            if (!$wasCompleted && $paymentAmount > 0 && $paymentMethod !== null) {
                PosRegister::assertDrawerForCash($paymentMethod);
            }
        }

        $hasBranchOverride = $request->has('branch_id');

        // An omitted customer_id keeps the stored one — a payload that
        // doesn't resend it can't silently orphan a receivable. An
        // explicit null still clears it (walk-in), which the credit
        // check inside then rejects if any balance is due.
        $updateCustomerId = array_key_exists('customer_id', $validated)
            ? $validated['customer_id']
            : $sale->customer_id;

        DB::transaction(function () use ($validated, $sale, $oldValues, $invoiceDiscountType, $invoiceDiscountValue, $invoiceDiscountAmount, $orderTaxRateModel, $orderTax, $orderTaxAmount, $itemTaxes, $shippingCharges, $branchId, $wasCompleted, $willBeCompleted, $existingPaymentsTotal, $paymentAmount, $paymentMethod, $finalGrandTotal, $existingItemsById, $submittedItemIds, $existingMovementMap, $existingMovementIds, $hasBranchOverride, $existingBatchQuantities, $activeRegister, $returnedQuantities, $updateCustomerId) {
            // The invoice number a draft→completed update lands on is minted
            // BEFORE the deduction loop (movements must stamp the landing
            // INV-…, not the stale DRT-…) but INSIDE the transaction, so a
            // failed update never burns a sequence slot.
            $finalInvoiceNo = (! $wasCompleted && $willBeCompleted)
                ? Sale::generateInvoiceNo()
                : $sale->invoice_no;
            // The stock/payment logic below was planned against the status
            // read before the transaction — a concurrent edit (e.g. two
            // "complete this draft" PUTs) must not re-apply it.
            StateLock::assert($sale, $wasCompleted ? Sale::LIVE_STATUSES : 'DRAFT', 'This sale was modified by another request. Reload and try again.');

            if ($wasCompleted) {
                foreach ($sale->items as $existingItem) {
                    $product = $existingItem->product ?? Product::find($existingItem->product_id);
                    if (!$product || !$product->track_stock) {
                        continue;
                    }

                    $qty = (float) $existingItem->quantity;
                    // Per-batch restore — puts each consumed portion back
                    // into the lot it actually came from (legacy items fall
                    // back to batch_id).
                    SaleItemBatch::restoreFrom($existingItem);

                    $masterStock = MasterProductStock::getOrCreateForProduct($existingItem->product_id, $branchId);
                    $masterStock->addQuantity($qty);
                }
            }

            $legacyItemPool = $existingItemsById
                ->reject(fn ($existingItem, $id) => in_array((int) $id, $submittedItemIds->all(), true))
                ->sortBy('id')
                ->values()
                ->all();

            $usedSaleItemIds = [];
            $processedItems = [];
            $grossSubtotal = 0;
            $discountTotal = 0;
            $netSubtotal = 0;
            $taxTotal = 0;

            foreach ($validated['items'] as $i => $item) {
                $qty = (float) $item['quantity'];
                $unitPrice = (float) $item['unit_price'];
                $grossBase = $qty * $unitPrice;
                $discountAmount = $this->calculateDiscountAmount($grossBase, $item['discount_type'], (float) $item['discount_value']);
                $line = TaxResolver::computeLine($grossBase - $discountAmount, $itemTaxes[$i]['rate'], $itemTaxes[$i]['tax_type']);
                $netBase = $line['net_base'];
                $taxAmount = $line['tax_amount'];
                $lineTotal = $line['line_total'];

                $batchId = $item['batch_id'] ?? null;
                $batch = $batchId ? ProductBatch::find($batchId) : null;

                // Get unit_cost from the product's weighted average cost.
                // Falls back to cost_price if WAC hasn't been calculated yet (is 0).
                $product = Product::find($item['product_id']);
                $wac = (float) ($product?->weighted_average_cost ?? 0);
                $unitCost = $wac > 0 ? $wac : (float) ($product?->cost_price ?? 0);

                $saleItem = null;
                $sourceItemId = null;
                $submittedId = !empty($item['id']) ? (int) $item['id'] : null;

                if ($submittedId && $existingItemsById->has($submittedId)) {
                    $saleItem = $existingItemsById[$submittedId];
                    $sourceItemId = $saleItem->id;
                } elseif (!empty($legacyItemPool)) {
                    $saleItem = array_shift($legacyItemPool);
                    $sourceItemId = $saleItem->id;
                }

                $itemPayload = [
                    'product_id' => $item['product_id'],
                    'batch_id' => $batchId,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'unit_cost' => $unitCost,
                    'discount_type' => $item['discount_type'],
                    'discount_value' => $item['discount_value'],
                    'discount_amount' => $discountAmount,
                    'tax_rate' => $itemTaxes[$i]['rate'],
                    'tax_rate_id' => $itemTaxes[$i]['tax_rate_id'],
                    'tax_amount' => $taxAmount,
                    'net_base' => $netBase,
                    'line_total' => $lineTotal,
                    'notes' => $item['notes'] ?? null,
                ];

                if ($saleItem) {
                    $saleItem->update($itemPayload);
                    // Rewritten line — its old batch attribution is stale;
                    // the deduction below records fresh splits.
                    $saleItem->batchSplits()->delete();
                } else {
                    $saleItem = SaleItem::create(array_merge([
                        'sale_id' => $sale->id,
                    ], $itemPayload));
                }

                $usedSaleItemIds[] = $saleItem->id;
                $processedItems[] = [
                    'sale_item' => $saleItem,
                    'source_item_id' => $sourceItemId,
                    'batch' => $batch,
                    'unit_cost' => $unitCost,
                ];

                $grossSubtotal += $grossBase;
                $discountTotal += $discountAmount;
                $netSubtotal += $netBase;
                $taxTotal += $taxAmount;
            }

            // sales_return_items.original_sale_item_id cascades on
            // sale_items delete — removing a line a return references
            // would silently erase the return's rows. Returns have no
            // delete path, so referenced lines can never be removed.
            $doomedItemIds = $sale->items()->whereNotIn('id', $usedSaleItemIds)->pluck('id');
            if ($doomedItemIds->isNotEmpty()
                && \App\Models\POSbot\SalesReturnItem::whereIn('original_sale_item_id', $doomedItemIds)->exists()) {
                throw new HttpResponseException(response()->json([
                    'message' => __('Cannot remove items that have recorded returns — the return history must keep its line references.'),
                ], 422));
            }
            $sale->items()->whereNotIn('id', $usedSaleItemIds)->delete();

            $keptMovementIds = [];
            if ($willBeCompleted) {
                $customer = $updateCustomerId ? Customer::find($updateCustomerId) : null;

                foreach ($processedItems as $processedItem) {
                    /** @var SaleItem $saleItem */
                    $saleItem = $processedItem['sale_item'];
                    $product = Product::find($saleItem->product_id);
                    if (!$product || !$product->track_stock) {
                        continue;
                    }

                    $qty = (float) $saleItem->quantity;
                    $batch = $processedItem['batch'];
                    $batchId = $saleItem->batch_id;

                    // Atomic guarded decrements — the restores above already
                    // ran, so availability here reflects post-restore stock.
                    $batchSplits = [];
                    if ($batchId && $batch) {
                        // Never deduct a batch that belongs to another product.
                        if ((int) $batch->product_id !== (int) $saleItem->product_id) {
                            throw new HttpResponseException(response()->json([
                                'message' => __('Batch :p1 does not belong to product :p2.', ['p1' => $batch->batch_number, 'p2' => $product->name]),
                            ], 422));
                        }
                        // A batch already on this sale was just restored and is
                        // being re-deducted — net zero, so expiry only blocks
                        // batches newly introduced by this update.
                        if (! isset($existingBatchQuantities[$batchId])) {
                            BatchExpiryPolicy::assertSellable($batch, $product);
                        }
                        if (! $batch->subtractQuantityIfAvailable($qty)) {
                            throw new HttpResponseException(response()->json([
                                'message' => __('Insufficient stock in batch :p1 for product :p2. Available: ', ['p1' => $batch->batch_number, 'p2' => $product->name]).(float) $batch->fresh()->current_quantity.", Requested: {$qty}",
                            ], 422));
                        }
                        $batchSplits[] = ['batch_id' => $batchId, 'quantity' => $qty, 'batch_number' => $batch->batch_number];
                    } else {
                        // Batchless item — for lot/expiry-tracked products,
                        // multi-batch FEFO consumes the earliest-expiring
                        // sellable batches so tracked stock drains the right
                        // batch instead of just master stock.
                        $fefoRemaining = $qty;
                        if ($product->lot_batch_tracking || $product->expiry_tracking) {
                            // Expiry guard BEFORE FEFO — the net demand on
                            // unexpired stock is the line minus units already
                            // sold through batches that are expired TODAY
                            // (restored then re-leaving = net-zero, the same
                            // exemption explicit-batch lines get). Asserting
                            // only the FEFO remainder would still count the
                            // sellable units being consumed, letting expired
                            // stock leak out unattributed.
                            $grandfatheredExpired = 0.0;
                            $priorItem = $processedItem['source_item_id']
                                ? $existingItemsById->get($processedItem['source_item_id'])
                                : null;
                            if ($priorItem && $priorItem->batchSplits->isNotEmpty()) {
                                foreach ($priorItem->batchSplits as $priorSplit) {
                                    $priorSplitBatch = $priorSplit->batch;
                                    if ($priorSplitBatch && BatchExpiryPolicy::isExpired($priorSplitBatch)) {
                                        $grandfatheredExpired += (float) $priorSplit->quantity;
                                    }
                                }
                            } elseif ($priorItem && $priorItem->batch_id) {
                                $priorBatch = ProductBatch::find($priorItem->batch_id);
                                if ($priorBatch && BatchExpiryPolicy::isExpired($priorBatch)) {
                                    $grandfatheredExpired = (float) $priorItem->quantity;
                                }
                            }
                            BatchExpiryPolicy::assertNotOnlyExpiredStock(
                                $product, $branchId, max(0, $qty - $grandfatheredExpired)
                            );

                            foreach (BatchExpiryPolicy::scopeSellable(
                                ProductBatch::where('product_id', $product->id)
                                    ->where('current_quantity', '>', 0)
                                    ->when($branchId !== null,
                                        fn ($q) => $q->where('branch_id', $branchId),
                                        fn ($q) => $q->whereNull('branch_id'))
                            )
                                ->orderByRaw('expiry_date IS NULL')
                                ->orderBy('expiry_date', 'asc')
                                ->get() as $fefo) {
                                if ($fefoRemaining <= 0) {
                                    break;
                                }
                                $take = min((float) $fefo->current_quantity, $fefoRemaining);
                                if ($take <= 0 || ! $fefo->subtractQuantityIfAvailable($take)) {
                                    $fefo->refresh();
                                    $take = min((float) $fefo->current_quantity, $fefoRemaining);
                                    if ($take <= 0 || ! $fefo->subtractQuantityIfAvailable($take)) {
                                        continue;
                                    }
                                }
                                if (! $batchId) {
                                    $batch = $fefo;
                                    $batchId = $fefo->id;
                                    $saleItem->update(['batch_id' => $batchId]);
                                }
                                $batchSplits[] = ['batch_id' => $fefo->id, 'quantity' => $take, 'batch_number' => $fefo->batch_number];
                                $fefoRemaining -= $take;
                            }
                        }

                    }

                    // Per-batch attribution — which lots actually supplied
                    // this line (drives pro-rata returns + reversals).
                    if ($batchSplits) {
                        SaleItemBatch::recordFor($saleItem, $batchSplits);
                    }

                    $masterStock = MasterProductStock::getOrCreateForProduct($saleItem->product_id, $branchId);
                    if (! $masterStock->subtractQuantityIfAvailable($qty)) {
                        throw new HttpResponseException(response()->json([
                            'message' => __('Insufficient stock for product :p1. Available: ', ['p1' => $product->name]).(float) $masterStock->fresh()->available_quantity.", Requested: {$qty}",
                        ], 422));
                    }
                    $movementBase = [
                        'company_id' => $sale->company_id,
                        'product_id' => $saleItem->product_id,
                        'branch_id' => $branchId,
                        'movement_type' => 'POS_SALE',
                        'reference_no' => $finalInvoiceNo,
                        'reference_type' => 'SALE',
                        'party_name' => $customer?->name ?? 'Walk-in Customer',
                        'unit_cost' => $processedItem['unit_cost'],
                        'user_id' => Auth::id(),
                        'user_name' => Auth::user()?->name,
                        'notes' => "Sale: {$finalInvoiceNo}",
                    ];

                    // One movement per consumed portion; the mapped prior
                    // movement absorbs the first payload in place, later
                    // portions append — stale extra movements are pruned
                    // by the keptMovementIds diff below.
                    $existingMovement = $processedItem['source_item_id'] ? ($existingMovementMap[$processedItem['source_item_id']] ?? null) : null;
                    foreach (SaleItemBatch::movementPayloads($batchSplits, $qty, (float) $masterStock->quantity, $movementBase) as $movementPayload) {
                        if ($existingMovement) {
                            $existingMovement->update($movementPayload);
                            $keptMovementIds[] = $existingMovement->id;
                            $existingMovement = null;
                        } else {
                            $keptMovementIds[] = StockMovement::log($movementPayload)->id;
                        }
                    }
                }
            }

            $movementIdsToDelete = array_values(array_diff($existingMovementIds, $keptMovementIds));
            if (!empty($movementIdsToDelete)) {
                StockMovement::withoutGlobalScopes()
                    ->where('company_id', $sale->company_id)
                    ->whereIn('id', $movementIdsToDelete)
                    ->delete();
            }

            $totalPaid = $existingPaymentsTotal;
            if (!$wasCompleted && $paymentAmount > 0 && $willBeCompleted) {
                // The amount applied is capped at the outstanding balance;
                // excess cash tendered is recorded as change given.
                $appliedAmount = min($paymentAmount, max(0, $finalGrandTotal - $existingPaymentsTotal));
                $changeGiven = round($paymentAmount - $appliedAmount, 4);

                $createdPayment = SalePayment::create([
                    'payment_no' => SalePayment::generatePaymentNo(),
                    'sale_id' => $sale->id,
                    'payment_date' => $validated['payment']['date'],
                    'amount' => $appliedAmount,
                    'tendered_amount' => $paymentAmount,
                    'change_given' => $changeGiven,
                    'payment_method' => $paymentMethod,
                    'payment_account_id' => $paymentMethod === 'STORE_CREDIT'
                        ? null
                        : ($validated['payment']['payment_account_id']
                            ?? ($paymentMethod === 'CASH' ? $activeRegister?->payment_account_id : null)),
                    'reference_no' => $validated['payment']['reference_no'] ?? null,
                    'notes' => $validated['payment']['notes'] ?? null,
                    'created_by' => Auth::id(),
                    'collected_by' => Auth::id(),
                ]);

                // Store credit redemption debits the customer's held
                // balance — insufficient credit aborts the whole update.
                if ($paymentMethod === 'STORE_CREDIT' && $appliedAmount > 0 && $sale->customer) {
                    app(\App\Services\POSbot\CustomerCreditService::class)->redeem(
                        $sale->customer,
                        $appliedAmount,
                        'sale_payment',
                        $createdPayment->id,
                        "Store credit redeemed on {$finalInvoiceNo}",
                        $sale->branch_id
                    );
                }
                $totalPaid += $appliedAmount;
            }

            // Returned goods shrink what is owed — due and payment status
            // compare against the return-adjusted total, not the raw total.
            $effectiveTotal = max(0, $finalGrandTotal - (float) $sale->total_returned_amount);
            $balanceDue = round(max(0, $effectiveTotal - $totalPaid), 4);
            $paymentStatus = $totalPaid <= 0 ? 'UNPAID' : ($totalPaid >= $effectiveTotal ? 'PAID' : 'PARTIALLY_PAID');

            // Completing (or raising the due on) a sale extends credit —
            // same ceiling check as store(). previousDue excludes this
            // sale's existing balance so corrections aren't blocked.
            if ($willBeCompleted) {
                CreditPolicy::assertCanExtend(
                    $updateCustomerId,
                    $balanceDue,
                    $sale->id,
                    $wasCompleted ? (float) $sale->balance_due : 0.0
                );
            }

            // When a draft is being completed via edit, assign a real invoice number
            $updateData = [
                'customer_id' => $updateCustomerId,
                'sales_person_id' => $validated['sales_person_id'] ?? null,
                'sale_date' => $validated['sale_date'],
                'due_date' => $validated['due_date'] ?? null,
                'price_type' => $validated['price_type'] ?? 'retail',
                'status' => $validated['status'],
                'notes' => $validated['notes'] ?? null,
                'invoice_discount_type' => $invoiceDiscountType,
                'invoice_discount_value' => $invoiceDiscountValue,
                'invoice_discount_amount' => $invoiceDiscountAmount,
                'order_tax_rate' => $orderTax['order_tax_rate'],
                'order_tax_rate_id' => $orderTax['order_tax_rate_id'],
                'order_tax_amount' => $orderTaxAmount,
                'shipping_address' => $validated['shipping_address'] ?? null,
                'shipping_charges' => $shippingCharges,
                'shipping_status' => $validated['shipping_status'] ?? 'PENDING',
                'delivered_to' => $validated['delivered_to'] ?? null,
                'delivery_person' => $validated['delivery_person'] ?? null,
                'shipping_document' => $validated['shipping_document'] ?? null,
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'net_subtotal' => $netSubtotal,
                'tax_total' => $taxTotal,
                'grand_total' => $finalGrandTotal,
                'amount_paid' => $totalPaid,
                'balance_due' => $balanceDue,
                'payment_status' => $paymentStatus,
            ];

            // A sale with live returns keeps its return lifecycle — the
            // submitted 'COMPLETED' must not silently downgrade it.
            if ($validated['status'] === 'COMPLETED' && $returnedQuantities->isNotEmpty()) {
                $updateData['status'] = (float) $sale->total_returned_amount >= $finalGrandTotal - 0.0001
                    ? 'FULLY_RETURNED'
                    : 'PARTIALLY_RETURNED';
            }

            if (!$wasCompleted && $willBeCompleted) {
                $updateData['invoice_no'] = $finalInvoiceNo;
                // Attribute the completed sale to the open drawer so cash
                // payments against it reconcile on that register's Z-report.
                $updateData['register_id'] = $sale->register_id ?? $activeRegister?->id;
            }

            if ($hasBranchOverride) {
                $updateData['branch_id'] = $branchId;
            }

            $sale->update($updateData);

            if ($willBeCompleted) {
                app(AccountingPoster::class)->postSale($sale->fresh());
                // The draft→completed flip earns the loyalty the document
                // already carries — store() only commits it for sales
                // created COMPLETED, so this transition posts it here.
                if (! $wasCompleted) {
                    $this->commitStoredLoyalty($sale->fresh());
                }
            }

            // Audit inside the transaction — a rolled-back edit leaves no
            // audit row, and a failed audit write rolls the edit back too.
            $newValues = $sale->fresh()->getAttributes();
            $this->logAudit('updated', $sale, $oldValues, $newValues);

            if ($wasCompleted) {
                $this->logAudit('completed_sale_edited', $sale, $oldValues, $newValues + [
                    '_completed_sale_edit' => [
                        'reason' => $validated['edit_reason'] ?? null,
                        'previous_total' => (float) ($oldValues['grand_total'] ?? 0),
                        'new_total' => (float) ($newValues['grand_total'] ?? 0),
                        'amount_paid' => (float) ($oldValues['amount_paid'] ?? 0),
                        'previous_payment_status' => $oldValues['payment_status'] ?? null,
                        'total_reduced' => (float) ($newValues['grand_total'] ?? 0) < (float) ($oldValues['grand_total'] ?? 0),
                    ],
                ]);
            }
        });

        $newValues = $sale->fresh()->getAttributes();

        // Completed-sale rewrites get a dedicated, queryable audit event with
        // the reason and the totals delta — plus a notification so post-payment
        // edits are visible instead of buried in generic 'updated' rows.
        if ($wasCompleted) {
            $editMeta = [
                '_completed_sale_edit' => [
                    'reason' => $validated['edit_reason'],
                    'previous_total' => (float) ($oldValues['grand_total'] ?? 0),
                    'new_total' => (float) ($newValues['grand_total'] ?? 0),
                    'amount_paid' => (float) ($oldValues['amount_paid'] ?? 0),
                    'previous_payment_status' => $oldValues['payment_status'] ?? null,
                    'total_reduced' => (float) ($newValues['grand_total'] ?? 0) < (float) ($oldValues['grand_total'] ?? 0),
                ],
            ];

            app(\App\Support\NotificationDispatcher::class)->trigger('completed_sale_edited', $sale, [
                'reason' => $validated['edit_reason'],
                'previous_total' => $editMeta['_completed_sale_edit']['previous_total'],
                'new_total' => $editMeta['_completed_sale_edit']['new_total'],
                'amount_paid' => $editMeta['_completed_sale_edit']['amount_paid'],
                'edited_by' => Auth::user()?->name,
            ]);
        }

        return response()->json([
            'message' => __('Sale updated successfully'),
            'data' => $this->loadSaleForResponse($sale->fresh()),
        ]);
    }

    /**
     * Non-cancelled returns pin a sale: deleting or rewriting it would
     * double-restore stock already returned and orphan the return records
     * and their posted journals. Cancel the returns first.
     */
    private function hasActiveReturns(Sale $sale): bool
    {
        return $sale->salesReturns()
            ->where('status', 'COMPLETED')
            ->exists();
    }

    public function destroy(Sale $sale): JsonResponse
    {
        $sale->load(['items.product', 'items.batch', 'customer', 'branch']);

        if ($this->hasActiveReturns($sale)) {
            return response()->json([
                'message' => __('This sale has recorded returns and cannot be deleted. Cancel the returns first.'),
            ], 422);
        }

        $oldValues = $sale->getAttributes();
        $branchId = $sale->branch_id;
        $invoiceNo = $sale->invoice_no;
        $customerName = $sale->customer?->name ?? 'Walk-in Customer';

        DB::transaction(function () use ($sale, $oldValues, $branchId, $invoiceNo) {
            // Two concurrent deletes must not restore stock twice.
            StateLock::assert($sale, null, 'This sale was modified by another request. Reload and try again.');
            if ($sale->trashed()) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(
                    response()->json(['message' => __('This sale has already been deleted.')], 422)
                );
            }

            // 1. Reverse all stock deductions (restore batch + master stock)
            foreach ($sale->items as $item) {
                $product = $item->product;
                if (!$product || !$product->track_stock) {
                    continue;
                }

                $qty = (float) $item->quantity;

                // Restore batch stock — per-batch portions go back to the
                // lots they actually came from (legacy items fall back to
                // the line's batch_id).
                SaleItemBatch::restoreFrom($item);

                // Restore master stock
                $masterStock = MasterProductStock::getOrCreateForProduct($item->product_id, $branchId);
                $masterStock->addQuantity($qty);
            }

            // 2. Delete original POS_SALE stock movements for this sale
            StockMovement::withoutGlobalScopes()
                ->where('company_id', $sale->company_id)
                ->where('reference_no', $invoiceNo)
                ->where('reference_type', 'SALE')
                ->where('movement_type', 'POS_SALE')
                ->delete();

            // 3. Soft-delete the sale (preserve items & payments for recycle bin restore)
            $sale->delete();

            // 4. Void the accounting journals — the sale document AND every
            // payment journal, so a trashed sale never holds live money in
            // the ledger. Restoring reposts them (TrashController::restore).
            app(AccountingPoster::class)->voidSale($sale, "Sale {$invoiceNo} deleted");

            $this->logAudit('deleted', null, $oldValues, null, $invoiceNo);
        });

        return response()->json(['message' => __('Sale moved to recycle bin. Stock reversed.')]);
    }

    /**
     * Complete a draft sale: validate stock, assign batches (FEFO),
     * deduct stock, log movements, and mark as COMPLETED.
     */
    public function complete(Request $request, Sale $sale): JsonResponse
    {
        if ($sale->status !== 'DRAFT') {
            return response()->json([
                'message' => __('Only draft sales can be completed.'),
            ], 422);
        }

        $branchId = $sale->branch_id ?: session('current_branch_id');
        $sale->load(['items.product', 'items.batch', 'customer', 'branch']);
        $oldValues = $sale->getAttributes();

        // Check stock availability for all items
        $shortages = [];
        foreach ($sale->items as $item) {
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
                    'draft_qty' => $qty,
                    'available_qty' => $availableQty,
                    'shortfall' => $qty - $availableQty,
                ];
            }
        }

        if (!empty($shortages)) {
            return response()->json([
                'message' => __('Some draft items are out of stock or insufficient. Please restock before completing.'),
                'data' => ['shortages' => $shortages],
            ], 422);
        }

        // Expiry is enforced inside the transaction on the batch actually
        // deducted — expired stock never leaves the building, so there is
        // no confirm_expired override.

        $customerName = $sale->customer?->name ?? 'Walk-in Customer';

        DB::transaction(function () use ($sale, $oldValues, $branchId, $customerName) {
            StateLock::assert($sale, 'DRAFT', 'Only draft sales can be completed.');

            // Mint inside the transaction — a failed completion never
            // burns an invoice number.
            $invoiceNo = Sale::generateInvoiceNo();

            foreach ($sale->items as $item) {
                $product = $item->product;
                if (!$product || !$product->track_stock) {
                    continue;
                }

                $qty = (float) $item->quantity;

                // A pre-assigned batch must still belong to this product,
                // to this sale's location, and must not have expired since
                // the draft was created — drafts keep stale batch ids and a
                // foreign or expired batch would corrupt attribution.
                if ($item->batch_id) {
                    $assigned = ProductBatch::find($item->batch_id);
                    if (! $assigned
                        || (int) $assigned->product_id !== (int) $item->product_id
                        || (int) ($assigned->branch_id ?? 0) !== (int) ($branchId ?? 0)
                        || BatchExpiryPolicy::isExpired($assigned)) {
                        $item->batch_id = null;
                        $item->save();
                    }
                }

                // Assign batch via FEFO if not already assigned — restricted
                // to this sale's location so stock never leaves another
                // branch's batch while this branch's master stock drops, and
                // to unexpired batches: expired stock never leaves the
                // building through a sale.
                $fefoRemaining = 0.0;
                $fefoDeducted = false;
                $batchSplits = [];
                if (!$item->batch_id && ($product->lot_batch_tracking || $product->expiry_tracking)) {
                    // Full-line guard BEFORE FEFO — same as store() and the
                    // quotation/proforma converts. onHand−expired must cover
                    // the whole line: asserting only the uncovered remainder
                    // would still count the sellable units FEFO is about to
                    // consume, letting expired stock leak out unattributed.
                    BatchExpiryPolicy::assertNotOnlyExpiredStock($product, $branchId, $qty);

                    // Multi-batch FEFO (same idiom as store/update/convert):
                    // consume earliest-expiring sellable batches until the
                    // line is covered; the first batch stamps the line.
                    $fefoRemaining = $qty;
                    foreach (BatchExpiryPolicy::scopeSellable(
                        ProductBatch::where('product_id', $product->id)
                            ->where('current_quantity', '>', 0)
                            ->when($branchId !== null,
                                fn ($q) => $q->where('branch_id', $branchId),
                                fn ($q) => $q->whereNull('branch_id'))
                    )
                        // Earliest expiry first — NULLs sort first on ASC
                        // in MySQL/SQLite, which would FEFO non-expiring
                        // stock before dated stock. IS NULL → 0/1 puts
                        // dated batches first and NULL batches last.
                        ->orderByRaw('expiry_date IS NULL')
                        ->orderBy('expiry_date', 'asc')
                        ->get() as $fefo) {
                        if ($fefoRemaining <= 0) {
                            break;
                        }
                        $take = min((float) $fefo->current_quantity, $fefoRemaining);
                        if ($take <= 0 || ! $fefo->subtractQuantityIfAvailable($take)) {
                            $fefo->refresh();
                            $take = min((float) $fefo->current_quantity, $fefoRemaining);
                            if ($take <= 0 || ! $fefo->subtractQuantityIfAvailable($take)) {
                                continue;
                            }
                        }
                        if (! $item->batch_id) {
                            $item->batch_id = $fefo->id;
                            $item->save();
                        }
                        $batchSplits[] = ['batch_id' => $fefo->id, 'quantity' => $take, 'batch_number' => $fefo->batch_number];
                        $fefoRemaining -= $take;
                        $fefoDeducted = true;
                    }
                }

                // Deduct batch stock — atomic guarded decrement so a
                // concurrent sale that drained the batch rolls this
                // completion back to a 422 instead of overselling. FEFO
                // batches were already deducted above.
                if ($item->batch_id && ! $fefoDeducted) {
                    $batch = ProductBatch::find($item->batch_id);
                    if ($batch && ! $batch->subtractQuantityIfAvailable($qty)) {
                        throw new HttpResponseException(response()->json([
                            'message' => __('Insufficient stock in batch :p1 for product :p2. Available: ', ['p1' => $batch->batch_number, 'p2' => $product->name]).(float) $batch->fresh()->current_quantity.", Requested: {$qty}",
                        ], 422));
                    }
                    $batchSplits[] = ['batch_id' => $item->batch_id, 'quantity' => $qty, 'batch_number' => $batch?->batch_number];
                }

                // Per-batch attribution — which lots actually supplied the
                // line (pro-rata returns + reversals). Rewritten draft
                // items lose stale attribution first.
                $item->batchSplits()->delete();
                SaleItemBatch::recordFor($item, $batchSplits);

                // Deduct master stock — same atomic guard.
                $masterStock = MasterProductStock::getOrCreateForProduct($product->id, $branchId);
                if (! $masterStock->subtractQuantityIfAvailable($qty)) {
                    throw new HttpResponseException(response()->json([
                        'message' => __('Insufficient stock for product :p1. Available: ', ['p1' => $product->name]).(float) $masterStock->fresh()->available_quantity.", Requested: {$qty}",
                    ], 422));
                }
                // Get unit cost
                $wac = (float) ($product->weighted_average_cost ?? 0);
                $unitCost = $wac > 0 ? $wac : (float) ($product->cost_price ?? 0);

                // Update unit_cost on the item
                $item->unit_cost = $unitCost;
                $item->save();

                foreach (SaleItemBatch::movementPayloads($batchSplits, $qty, (float) $masterStock->quantity, [
                    'company_id' => $sale->company_id,
                    'product_id' => $item->product_id,
                    'branch_id' => $branchId,
                    'movement_type' => 'POS_SALE',
                    'reference_no' => $invoiceNo,
                    'reference_type' => 'SALE',
                    'party_name' => $customerName,
                    'unit_cost' => $unitCost,
                    'user_id' => Auth::id(),
                    'user_name' => Auth::user()?->name,
                    'notes' => "Sale completed from draft: {$invoiceNo}",
                ]) as $movementPayload) {
                    StockMovement::log($movementPayload);
                }
            }

            $grandTotal = (float) $sale->grand_total;

            // Completion makes the whole total due — enforce the credit
            // ceiling (and the customer requirement) before flipping.
            CreditPolicy::assertCanExtend($sale->customer_id, $grandTotal, $sale->id);

            $sale->update([
                'invoice_no' => $invoiceNo,
                'status' => 'COMPLETED',
                'amount_paid' => 0,
                'balance_due' => $grandTotal,
                'payment_status' => 'UNPAID',
            ]);

            app(AccountingPoster::class)->postSale($sale->fresh());
            $this->commitStoredLoyalty($sale->fresh());

            $newValues = $sale->fresh()->getAttributes();
            $this->logAudit('completed', $sale, $oldValues, $newValues);
        });

        return response()->json([
            'message' => __('Draft sale completed successfully.'),
            'data' => $this->loadSaleForResponse($sale->fresh()),
        ]);
    }

    /**
     * Post the loyalty earn/redeem the document already carries.
     *
     * store() stamps loyalty_points_earned/redeemed on every sale — drafts
     * included — but only sales created COMPLETED hit commitSale there.
     * Drafts finished via complete()/update() would otherwise display
     * points that never reach the ledger. Guarded by the ledger
     * idempotency key so a repeat call is a no-op.
     */
    private function commitStoredLoyalty(Sale $sale): void
    {
        if (! app()->bound('loyalty.service')) {
            return;
        }
        $earned = (int) ($sale->loyalty_points_earned ?? 0);
        $redeemed = (int) ($sale->loyalty_points_redeemed ?? 0);
        if ($earned <= 0 && $redeemed <= 0) {
            return;
        }

        // Net-aware: a sale reverted to draft (VOID_* rows) then completed
        // again must repost the voided amount — checking only whether an
        // earn row exists would silently skip it. Post just the delta.
        $posted = \Modules\LoyaltyPromotions\Models\LpLoyaltyLedger::withoutGlobalScopes()
            ->where('company_id', (int) $sale->company_id)
            ->where('order_id', $sale->id)
            ->whereIn('reason', [
                'EARN', 'REFUND_EARN_REVERSAL', 'VOID_EARN',
                'REDEEM', 'REFUND_REDEEM_RESTORAL', 'VOID_REDEEM',
            ])
            ->selectRaw("
                SUM(CASE WHEN reason IN ('EARN','REFUND_EARN_REVERSAL','VOID_EARN') THEN delta ELSE 0 END) as net_earn,
                SUM(CASE WHEN reason IN ('REDEEM','REFUND_REDEEM_RESTORAL','VOID_REDEEM') THEN delta ELSE 0 END) as net_redeem
            ")->first();
        $needEarn = $earned - max(0, (int) round((float) ($posted->net_earn ?? 0)));
        $needRedeem = $redeemed + min(0, (int) round((float) ($posted->net_redeem ?? 0)));
        if ($needEarn <= 0 && $needRedeem <= 0) {
            return;
        }

        // A repost after a void needs its own idempotency key — the original
        // sale:{id}:earn is taken by the first post and unique-indexed.
        $priorPosts = \Modules\LoyaltyPromotions\Models\LpLoyaltyLedger::withoutGlobalScopes()
            ->where('company_id', (int) $sale->company_id)
            ->where('order_id', $sale->id)
            ->where('reason', 'EARN')
            ->count();
        app('loyalty.service')->commitSale($sale, [
            'loyalty' => [
                'points_to_earn' => $needEarn,
                'points_redeemed' => $needRedeem,
            ],
        ], null, $priorPosts > 0 ? "sale:{$sale->id}:recommit:{$priorPosts}" : null);
    }

    /**
     * Revert a completed sale back to draft: reverse all stock deductions,
     * delete stock movements and payments, clear batch assignments, set DRAFT.
     */
    public function makeDraft(Sale $sale): JsonResponse
    {
        // Returns take precedence over the status message — a PARTIALLY_
        // RETURNED sale must hear "cancel the returns", not "wrong status".
        if ($this->hasActiveReturns($sale)) {
            return response()->json([
                'message' => __('This sale has recorded returns and cannot be reverted to draft. Cancel the returns first.'),
            ], 422);
        }

        if ($sale->status !== 'COMPLETED') {
            return response()->json([
                'message' => __('Only completed sales can be reverted to draft.'),
            ], 422);
        }

        $sale->load(['items.product', 'items.batch', 'customer', 'branch', 'payments']);
        $oldValues = $sale->getAttributes();
        $branchId = $sale->branch_id ?: session('current_branch_id');
        $invoiceNo = $sale->invoice_no;
        $customerName = $sale->customer?->name ?? 'Walk-in Customer';

        DB::transaction(function () use ($sale, $oldValues, $branchId, $invoiceNo) {
            StateLock::assert($sale, 'COMPLETED', 'Only completed sales can be reverted to draft.');

            // 1. Reverse all stock deductions (restore batch + master stock)
            foreach ($sale->items as $item) {
                $product = $item->product;
                if (!$product || !$product->track_stock) {
                    continue;
                }

                $qty = (float) $item->quantity;

                // Restore batch stock — per-batch portions go back to the
                // lots they actually came from (legacy items fall back to
                // the line's batch_id).
                SaleItemBatch::restoreFrom($item);

                // Restore master stock
                $masterStock = MasterProductStock::getOrCreateForProduct($item->product_id, $branchId);
                $masterStock->addQuantity($qty);
            }

            // 2. Delete original POS_SALE stock movements for this sale
            StockMovement::withoutGlobalScopes()
                ->where('company_id', $sale->company_id)
                ->where('reference_no', $invoiceNo)
                ->where('reference_type', 'SALE')
                ->where('movement_type', 'POS_SALE')
                ->delete();

            // 3. Void the sale's journals BEFORE deleting payments — the
            // mirror reversals are the only surviving record of money
            // collected on this sale; a hard-deleted row orphans them.
            app(AccountingPoster::class)->voidSale($sale, "Sale {$invoiceNo} reverted to draft");

            // Loyalty posted on completion leaves the ledger with the sale —
            // claw the earn back / restore the redeem, same as the journals.
            if (app()->bound('loyalty.service')) {
                app('loyalty.service')->reverseSale($sale, "Sale {$invoiceNo} reverted to draft");
            }

            // 4. Delete all payments
            $sale->payments()->delete();

            // 5. Clear batch assignments and unit_cost on items (drafts don't
            // track these) — and drop the split rows too, or the draft keeps
            // displaying lots it no longer holds.
            foreach ($sale->items as $item) {
                $item->batchSplits()->delete();
                $item->update([
                    'batch_id' => null,
                    'unit_cost' => 0,
                ]);
            }

            // 6. Revert sale to draft state and assign a new draft number
            $sale->update([
                'invoice_no' => Sale::generateDraftNo(),
                'status' => 'DRAFT',
                'amount_paid' => 0,
                'balance_due' => 0,
                'payment_status' => 'UNPAID',
            ]);

            $newValues = $sale->fresh()->getAttributes();
            $this->logAudit('reverted_to_draft', $sale, $oldValues, $newValues);
        });

        return response()->json([
            'message' => __('Sale reverted to draft successfully. Stock restored, payments and stock movements removed.'),
            'data' => $this->loadSaleForResponse($sale->fresh()),
        ]);
    }

    /**
     * Convert a completed sale to a proforma: reverse all stock deductions,
     * create a new draft proforma with the same items, cancel the sale.
     */
    public function makeProforma(Sale $sale): JsonResponse
    {
        // Conversion deletes all sale_items — sales_return_items cascade
        // with them, so a sale that has returns can never be converted.
        if ($sale->salesReturns()->withTrashed()->exists()) {
            return response()->json([
                'message' => __('Cannot convert a sale that has recorded returns.'),
            ], 422);
        }

        if ($sale->status !== 'COMPLETED') {
            return response()->json([
                'message' => __('Only completed sales can be converted to a proforma.'),
            ], 422);
        }

        $sale->load(['items.product', 'items.batch', 'customer', 'branch', 'payments']);
        $oldValues = $sale->getAttributes();
        $branchId = $sale->branch_id ?: session('current_branch_id');
        $invoiceNo = $sale->invoice_no;
        $customerName = $sale->customer?->name ?? 'Walk-in Customer';

        $proforma = null;

        DB::transaction(function () use ($sale, $oldValues, $branchId, $invoiceNo, &$proforma) {
            StateLock::assert($sale, 'COMPLETED', 'Only completed sales can be converted to a proforma.');

            // 1. Reverse all stock deductions (restore batch + master stock)
            foreach ($sale->items as $item) {
                $product = $item->product;
                if (!$product || !$product->track_stock) {
                    continue;
                }

                $qty = (float) $item->quantity;

                // Restore batch stock — per-batch portions go back to the
                // lots they actually came from (legacy items fall back to
                // the line's batch_id).
                SaleItemBatch::restoreFrom($item);

                // Restore master stock
                $masterStock = MasterProductStock::getOrCreateForProduct($item->product_id, $branchId);
                $masterStock->addQuantity($qty);
            }

            // 2. Delete original POS_SALE stock movements for this sale
            StockMovement::withoutGlobalScopes()
                ->where('company_id', $sale->company_id)
                ->where('reference_no', $invoiceNo)
                ->where('reference_type', 'SALE')
                ->where('movement_type', 'POS_SALE')
                ->delete();

            // 3. Create a new draft proforma with the same line items
            $proformaNumber = Proforma::generateProformaNo();

            $proforma = Proforma::create([
                'company_id' => $sale->company_id,
                'branch_id' => $sale->branch_id,
                'proforma_number' => $proformaNumber,
                'customer_id' => $sale->customer_id,
                'sales_person_id' => $sale->sales_person_id,
                'proforma_date' => now()->toDateString(),
                'valid_until' => null,
                'status' => 'DRAFT',
                'payment_terms' => null,
                'expected_ship_date' => null,
                'invoice_discount_type' => $sale->invoice_discount_type ?: 'NONE',
                'invoice_discount_value' => (float) $sale->invoice_discount_value,
                'order_tax_rate' => (float) $sale->order_tax_rate,
                'notes' => $sale->notes,
                'created_by' => Auth::id(),
            ]);

            $grossSubtotal = 0;
            $discountTotal = 0;
            $netSubtotal = 0;
            $taxTotal = 0;
            $grandTotal = 0;

            foreach ($sale->items as $item) {
                $qty = (float) $item->quantity;
                $unitPrice = (float) $item->unit_price;
                $grossBase = $qty * $unitPrice;
                $discountAmount = (float) $item->discount_amount;
                $netBase = (float) $item->net_base;
                $taxRate = (float) $item->tax_rate;
                $taxAmount = (float) $item->tax_amount;
                $lineTotal = (float) $item->line_total;

                ProformaItem::create([
                    'proforma_id' => $proforma->id,
                    'product_id' => $item->product_id,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_type' => $item->discount_type,
                    'discount_value' => (float) $item->discount_value,
                    'discount_amount' => $discountAmount,
                    'tax_rate' => $taxRate,
                    'tax_rate_id' => $item->tax_rate_id,
                    'tax_amount' => $taxAmount,
                    'net_base' => $netBase,
                    'line_total' => $lineTotal,
                    'notes' => $item->notes ?? null,
                ]);

                $grossSubtotal += $grossBase;
                $discountTotal += $discountAmount;
                $netSubtotal += $netBase;
                $taxTotal += $taxAmount;
                $grandTotal += $lineTotal;
            }

            // Proformas carry no shipping — the doc total is the sale's
            // total minus shipping (lines + invoice discount + order tax
            // copy over verbatim).
            $invoiceDiscountAmount = (float) $sale->invoice_discount_amount;
            $orderTaxAmount = (float) $sale->order_tax_amount;

            $proforma->update([
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'invoice_discount_amount' => $invoiceDiscountAmount,
                'net_subtotal' => $netSubtotal,
                'tax_total' => $taxTotal,
                'order_tax_amount' => $orderTaxAmount,
                'grand_total' => $grandTotal - $invoiceDiscountAmount + $orderTaxAmount,
            ]);

            // 4. Void the sale's journals BEFORE deleting payments — the
            // reversal trail is the surviving record of collected money.
            app(AccountingPoster::class)->voidSale($sale, "Sale {$invoiceNo} converted to proforma");

            if (app()->bound('loyalty.service')) {
                app('loyalty.service')->reverseSale($sale, "Sale {$invoiceNo} converted to proforma");
            }

            // 5. Delete payments and sale items, mark sale as CONVERTED
            $sale->payments()->delete();
            $sale->items()->delete();
            $sale->update([
                'status' => 'CONVERTED',
                'amount_paid' => 0,
                'balance_due' => 0,
                'payment_status' => 'UNPAID',
            ]);

            $this->logAudit('converted_to_proforma', $sale, $oldValues, $sale->fresh()->getAttributes(), $invoiceNo);
        });

        return response()->json([
            'message' => __('Sale converted to proforma successfully. Stock reversed.'),
            'data' => [
                'proforma' => $proforma->load(['customer:id,name,code,phone', 'items.product:id,name,sku', 'salesPerson:id,name']),
            ],
        ], 201);
    }

    public function convertToQuotation(Sale $sale): JsonResponse
    {
        // Conversion deletes all sale_items — sales_return_items cascade
        // with them, so a sale that has returns can never be converted.
        if ($sale->salesReturns()->withTrashed()->exists()) {
            return response()->json([
                'message' => __('Cannot convert a sale that has recorded returns.'),
            ], 422);
        }

        if (!in_array($sale->status, ['COMPLETED'], true)) {
            return response()->json([
                'message' => __('Only completed sales can be converted to a quotation.'),
            ], 422);
        }

        $sale->load(['items.product', 'items.batch', 'customer', 'branch']);

        $oldValues = $sale->getAttributes();
        $branchId = $sale->branch_id;
        $invoiceNo = $sale->invoice_no;
        $customerName = $sale->customer?->name ?? 'Walk-in Customer';

        $quotation = null;

        DB::transaction(function () use ($sale, $oldValues, $branchId, $invoiceNo, &$quotation) {
            StateLock::assert($sale, 'COMPLETED', 'Only completed sales can be converted to a quotation.');

            // 1. Reverse all stock deductions (restore batch + master stock)
            foreach ($sale->items as $item) {
                $product = $item->product;
                if (!$product || !$product->track_stock) {
                    continue;
                }

                $qty = (float) $item->quantity;

                // Restore batch stock — per-batch portions go back to the
                // lots they actually came from (legacy items fall back to
                // the line's batch_id).
                SaleItemBatch::restoreFrom($item);

                // Restore master stock
                $masterStock = MasterProductStock::getOrCreateForProduct($item->product_id, $branchId);
                $masterStock->addQuantity($qty);
            }

            // 2. Delete original POS_SALE stock movements for this sale
            StockMovement::withoutGlobalScopes()
                ->where('company_id', $sale->company_id)
                ->where('reference_no', $invoiceNo)
                ->where('reference_type', 'SALE')
                ->where('movement_type', 'POS_SALE')
                ->delete();

            // 3. Create quotation from sale data
            $quoteNumber = Quotation::generateQuoteNo();
            $validUntil = now()->addDays(30)->toDateString();

            $quotation = Quotation::create([
                'company_id' => $sale->company_id,
                'branch_id' => $sale->branch_id,
                'quote_number' => $quoteNumber,
                'customer_id' => $sale->customer_id,
                'sales_person_id' => $sale->sales_person_id,
                'quote_date' => now()->toDateString(),
                'valid_until' => $validUntil,
                'status' => 'DRAFT',
                'invoice_discount_type' => $sale->invoice_discount_type ?: 'NONE',
                'invoice_discount_value' => (float) $sale->invoice_discount_value,
                'order_tax_rate' => (float) $sale->order_tax_rate,
                'notes' => $sale->notes,
                'created_by' => Auth::id(),
            ]);

            $grossSubtotal = 0;
            $discountTotal = 0;
            $netSubtotal = 0;
            $taxTotal = 0;
            $grandTotal = 0;

            foreach ($sale->items as $item) {
                $qty = (float) $item->quantity;
                $unitPrice = (float) $item->unit_price;
                $grossBase = $qty * $unitPrice;
                $discountAmount = (float) $item->discount_amount;
                $netBase = (float) $item->net_base;
                $taxRate = (float) $item->tax_rate;
                $taxAmount = (float) $item->tax_amount;
                $lineTotal = (float) $item->line_total;

                QuotationItem::create([
                    'quotation_id' => $quotation->id,
                    'product_id' => $item->product_id,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_type' => $item->discount_type,
                    'discount_value' => (float) $item->discount_value,
                    'discount_amount' => $discountAmount,
                    'tax_rate' => $taxRate,
                    'tax_rate_id' => $item->tax_rate_id,
                    'tax_amount' => $taxAmount,
                    'net_base' => $netBase,
                    'line_total' => $lineTotal,
                    'notes' => $item->notes ?? null,
                ]);

                $grossSubtotal += $grossBase;
                $discountTotal += $discountAmount;
                $netSubtotal += $netBase;
                $taxTotal += $taxAmount;
                $grandTotal += $lineTotal;
            }

            // Quotations carry no shipping — the doc total is the sale's
            // total minus shipping (lines + invoice discount + order tax
            // copy over verbatim).
            $invoiceDiscountAmount = (float) $sale->invoice_discount_amount;
            $orderTaxAmount = (float) $sale->order_tax_amount;

            $quotation->update([
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'invoice_discount_amount' => $invoiceDiscountAmount,
                'net_subtotal' => $netSubtotal,
                'tax_total' => $taxTotal,
                'order_tax_amount' => $orderTaxAmount,
                'grand_total' => $grandTotal - $invoiceDiscountAmount + $orderTaxAmount,
            ]);

            // Void the sale's journals BEFORE deleting payments — the
            // reversal trail is the surviving record of collected money.
            app(AccountingPoster::class)->voidSale($sale, "Sale {$invoiceNo} converted to quotation");

            if (app()->bound('loyalty.service')) {
                app('loyalty.service')->reverseSale($sale, "Sale {$invoiceNo} converted to quotation");
            }

            // Delete payments, items, and mark sale as converted
            $sale->payments()->delete();
            $sale->items()->delete();
            $sale->update([
                'status' => 'CONVERTED',
                'amount_paid' => 0,
                'balance_due' => 0,
                'payment_status' => 'UNPAID',
            ]);

            $this->logAudit('converted_to_quotation', $sale, $oldValues, $sale->fresh()->getAttributes(), $invoiceNo);
        });

        return response()->json([
            'message' => __('Sale converted to quotation successfully. Stock reversed.'),
            'data' => [
                'quotation' => $quotation->load(['customer:id,name,code,phone', 'items.product:id,name,sku', 'salesPerson:id,name']),
            ],
        ], 201);
    }

    public function pdf(Sale $sale)
    {
        $sale->load([
            'customer',
            'branch:id,name,code',
            'creator:id,name',
            'salesPerson:id,name',
            'items.product:id,name,sku,barcode',
            'items.batch:id,batch_number,expiry_date',
            'payments',
        ]);

        $company = Company::find($sale->company_id);
        $branding = $this->resolveCompanyBranding($company);
        $currencyCode = $company?->default_currency_code ?: '';
        $precision = (int) ($company?->default_currency_precision ?? 2);

        $pdf = Pdf::loadView('sales.pdf', [
            'sale' => $sale,
            'company' => $company,
            'logoBase64' => $branding['logoBase64'],
            'logoMime' => $branding['logoMime'],
            'letterheadBase64' => $branding['letterheadBase64'],
            'letterheadMime' => $branding['letterheadMime'],
            'currencyCode' => $currencyCode,
            'precision' => $precision,
        ]);

        return $pdf->stream("invoice-{$sale->invoice_no}.pdf");
    }

    public function packingSlip(Sale $sale)
    {
        $sale->load([
            'customer',
            'branch:id,name,code',
            'creator:id,name',
            'salesPerson:id,name',
            'items.product:id,name,sku,barcode',
            'items.batch:id,batch_number,expiry_date',
        ]);

        $company = Company::find($sale->company_id);
        $branding = $this->resolveCompanyBranding($company);
        $currencyCode = $company?->default_currency_code ?: '';
        $precision = (int) ($company?->default_currency_precision ?? 2);

        $pdf = Pdf::loadView('sales.packing-slip', [
            'sale' => $sale,
            'company' => $company,
            'logoBase64' => $branding['logoBase64'],
            'logoMime' => $branding['logoMime'],
            'currencyCode' => $currencyCode,
            'precision' => $precision,
        ]);

        return $pdf->stream("packing-slip-{$sale->invoice_no}.pdf");
    }

    public function deliveryNote(Sale $sale)
    {
        $sale->load([
            'customer',
            'branch:id,name,code',
            'creator:id,name',
            'salesPerson:id,name',
            'items.product:id,name,sku,barcode',
            'items.batch:id,batch_number,expiry_date',
        ]);

        $company = Company::find($sale->company_id);
        $branding = $this->resolveCompanyBranding($company);
        $currencyCode = $company?->default_currency_code ?: '';
        $precision = (int) ($company?->default_currency_precision ?? 2);

        $pdf = Pdf::loadView('sales.delivery-note', [
            'sale' => $sale,
            'company' => $company,
            'logoBase64' => $branding['logoBase64'],
            'logoMime' => $branding['logoMime'],
            'currencyCode' => $currencyCode,
            'precision' => $precision,
        ]);

        return $pdf->stream("delivery-note-{$sale->invoice_no}.pdf");
    }

    /**
     * Thermal receipt — HTML (not DomPDF) so @page {size: <w>mm auto} lets the
     * browser size the document to the content for continuous roll printers.
     * Layout honors the company's receipt_settings.
     */
    public function receipt(Sale $sale)
    {
        $sale->load([
            'customer',
            'branch:id,name,code',
            'creator:id,name',
            'salesPerson:id,name',
            'items.product:id,name,sku,barcode',
            'payments',
        ]);

        $company = Company::find($sale->company_id);
        $branding = $this->resolveCompanyBranding($company);

        $rs = $company->receipt_settings ?? [];
        $paperWidth = in_array((int) ($rs['paper_width'] ?? 80), [58, 80], true)
            ? (int) $rs['paper_width']
            : 80;
        $copies = max(1, min(3, (int) ($rs['copies'] ?? 1)));

        $barcodeDataUri = null;
        if (!empty($rs['show_barcode'])) {
            try {
                $generator = new \Picqer\Barcode\BarcodeGeneratorPNG();
                $barcodeDataUri = 'data:image/png;base64,' . base64_encode(
                    $generator->getBarcode($sale->invoice_no, $generator::TYPE_CODE_128, 2, 40)
                );
            } catch (\Throwable $e) {
                $barcodeDataUri = null;
            }
        }

        // Loyalty & promotions breakdown — empty when the module is off.
        $promoRows = collect();
        $loyaltyBalance = null;
        if (app()->bound('loyalty.pricing')) {
            $promoRows = \Modules\LoyaltyPromotions\Models\LpSalePromotion::withoutGlobalScopes()
                ->where('company_id', $sale->company_id)
                ->where('sale_id', $sale->id)
                ->get(['label', 'code', 'amount']);
            if ($sale->customer_id) {
                $loyaltyBalance = \Modules\LoyaltyPromotions\Models\LpLoyaltyAccount::withoutGlobalScopes()
                    ->where('company_id', $sale->company_id)
                    ->where('customer_id', $sale->customer_id)
                    ->value('current_balance');
            }
        }

        return response()->view('sales.receipt', [
            'sale' => $sale,
            'company' => $company,
            'logoBase64' => $branding['logoBase64'],
            'logoMime' => $branding['logoMime'],
            'currencyCode' => $company?->default_currency_code ?: '',
            'precision' => (int) ($company?->default_currency_precision ?? 2),
            'paperWidth' => $paperWidth,
            'copies' => $copies,
            'showLogo' => (bool) ($rs['show_logo'] ?? true),
            'showCustomer' => (bool) ($rs['show_customer'] ?? true),
            'showCashier' => (bool) ($rs['show_cashier'] ?? true),
            'showTaxBreakdown' => (bool) ($rs['show_tax_breakdown'] ?? false),
            'showDueBalance' => (bool) ($rs['show_due_balance'] ?? true),
            'barcodeDataUri' => $barcodeDataUri,
            'headerNote' => trim((string) ($rs['header_note'] ?? '')),
            'footerText' => trim((string) ($rs['footer_text'] ?? '')),
            'promoRows' => $promoRows,
            'loyaltyBalance' => $loyaltyBalance,
        ]);
    }

    private function resolveCompanyBranding(?Company $company): array
    {
        $logoBase64 = null;
        $logoMime = 'image/png';
        $letterheadBase64 = null;
        $letterheadMime = 'image/png';

        if ($company) {
            // Logo
            [$logoBase64, $logoMime] = $this->loadBrandingAsset(
                $company->getAttributes()['logo_path'] ?? null,
                'logos',
                $logoMime,
            );

            // Letterhead
            [$letterheadBase64, $letterheadMime] = $this->loadBrandingAsset(
                $company->getAttributes()['letterhead_path'] ?? null,
                'letterheads',
                $letterheadMime,
            );
        }

        return [
            'logoBase64' => $logoBase64,
            'logoMime' => $logoMime,
            'letterheadBase64' => $letterheadBase64,
            'letterheadMime' => $letterheadMime,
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
     * Resolve the authoritative tax for each submitted line plus the order tax.
     *
     *  - Absent tax_rate_id → the product's configured rate (create) or the
     *    item's stored snapshot (update); the numeric tax_rate request field
     *    is never trusted.
     *  - A submitted tax_rate_id that differs from the expected rate requires
     *    the sales.tax_override permission.
     *  - order_tax_rate_id selects a configured additive rate — any creator
     *    may apply it; on update, omitting it preserves the stored order tax.
     *
     * @return array{0: array<int, array{rate: float, tax_rate_id: int|null, tax_type: string}>, 1: \App\Models\POSbot\TaxRate|null}
     */
    private function resolveTaxOverrides(array $validated, ?Sale $sale = null): array
    {
        $canOverride = (bool) (Auth::user()?->hasPermission('sales.tax_override'));
        $products = Product::whereIn('id',
            collect($validated['items'])->pluck('product_id')->unique()->all()
        )->get()->keyBy('id');
        $existingById = $sale ? $sale->items->keyBy('id') : collect();

        $resolved = [];
        $violations = [];

        foreach ($validated['items'] as $i => $item) {
            $product = $products->get((int) $item['product_id']);
            $taxType = ($product?->tax_type === 'inclusive') ? 'inclusive' : 'exclusive';
            $submitted = isset($item['tax_rate_id']) && $item['tax_rate_id'] !== null && $item['tax_rate_id'] !== ''
                ? (int) $item['tax_rate_id'] : null;
            $stored = !empty($item['id']) ? $existingById->get((int) $item['id']) : null;
            $expectedId = $stored
                ? ($stored->tax_rate_id ? (int) $stored->tax_rate_id : null)
                : ($product?->tax_rate_id ? (int) $product->tax_rate_id : null);

            if ($submitted !== null) {
                if ($submitted !== $expectedId && ! $canOverride) {
                    $violations[] = ($product?->name ?? "Item " . ($i + 1)) . ': tax rate change requires sales.tax_override';
                }
                $rate = TaxResolver::find($submitted);
                $resolved[$i] = [
                    'rate' => $rate?->effectiveRate() ?? 0.0,
                    'tax_rate_id' => $rate?->id,
                    'tax_type' => $taxType,
                ];
            } elseif ($stored) {
                // Preserve the item's stored snapshot — editing quantity must
                // not silently re-rate a line a manager priced differently.
                $resolved[$i] = [
                    'rate' => (float) $stored->tax_rate,
                    'tax_rate_id' => $stored->tax_rate_id ? (int) $stored->tax_rate_id : null,
                    'tax_type' => $taxType,
                ];
            } else {
                $resolved[$i] = TaxResolver::forItem($product);
            }
        }

        if ($violations) {
            throw new HttpResponseException(response()->json([
                'message' => __("Changing a line's tax rate requires the sales.tax_override permission."),
                'tax_override_required' => true,
                'violations' => $violations,
            ], 403));
        }

        // Order tax: additive charge from a configured rate. The key being
        // ABSENT on update preserves the stored order tax; an explicit null
        // clears it.
        $orderRateId = array_key_exists('order_tax_rate_id', $validated)
            ? ($validated['order_tax_rate_id'] ? (int) $validated['order_tax_rate_id'] : null)
            : ($sale?->order_tax_rate_id ? (int) $sale->order_tax_rate_id : null);
        $orderRateModel = $orderRateId ? TaxResolver::find($orderRateId) : null;

        return [$resolved, $orderRateModel];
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

    private function mapSaleItemsToMovements(Sale $sale): array
    {
        $candidateMovements = StockMovement::withoutGlobalScopes()
            ->where('company_id', $sale->company_id)
            ->where('reference_no', $sale->invoice_no)
            ->where('movement_type', 'POS_SALE')
            ->orderBy('id')
            ->get();

        $movementPools = [];
        foreach ($candidateMovements->sortBy(function ($movement) {
            return $movement->reference_type === 'SALE' ? 0 : 1;
        })->values() as $movement) {
            $key = $this->stockMovementMatchKey($movement->product_id, $movement->batch_id);
            $movementPools[$key] ??= [];
            $movementPools[$key][] = $movement;
        }

        $mapped = [];
        foreach ($sale->items->sortBy('id')->values() as $item) {
            $key = $this->stockMovementMatchKey($item->product_id, $item->batch_id);
            if (!empty($movementPools[$key])) {
                $mapped[$item->id] = array_shift($movementPools[$key]);
            }
        }

        return [$mapped, $candidateMovements->pluck('id')->map(fn ($id) => (int) $id)->all()];
    }

    private function stockMovementMatchKey(int $productId, $batchId): string
    {
        return $productId . ':' . ($batchId ?: 0);
    }

    /**
     * @param bool $withEditData When false, skip the per-item stock/batch
     *        enrichment (available_qty + batch dropdown options) — it costs
     *        ~2 queries per line item and is only needed by the edit form.
     *        Read-only views should call with ?for_edit=0 (the default).
     */
    private function loadSaleForResponse(Sale $sale, bool $withEditData = true): Sale
    {
        $sale->load([
            'customer',
            'branch:id,name,code',
            'creator:id,name',
            'salesPerson:id,name',
            'items.product:id,name,sku,barcode,track_stock,lot_batch_tracking,tax_rate_id,tax_type',
            'items.batch:id,batch_number,expiry_date',
            'payments.creator:id,name',
            // Refunds against this invoice — the payment-records section
            // shows them as negative rows so the ledger reconciles to
            // amount_paid (which refunds reduce).
            'refunds.creator:id,name',
            'refunds.salesReturn:id,return_number',
        ]);

        // Per-line returned quantities — the invoice stays immutable
        // (grand_total/quantities keep their original values), so the UI
        // shows "sold X, returned R" per line instead of mutated totals.
        $returnedQuantities = \App\Models\POSbot\SalesReturnItem::query()
            ->selectRaw('original_sale_item_id, SUM(quantity) as qty')
            ->whereHas('salesReturn', fn ($q) => $q->where('original_sale_id', $sale->id)->where('status', 'COMPLETED'))
            ->groupBy('original_sale_item_id')
            ->pluck('qty', 'original_sale_item_id');
        $sale->items->each(function ($item) use ($returnedQuantities) {
            $item->returned_qty = (float) ($returnedQuantities[$item->id] ?? 0);
            // Per-batch attribution — which lots supplied the line
            // (multi-batch FEFO splits show as "A×10 + B×10").
            $item->batch_splits = $item->batchSplits()
                ->with('batch:id,batch_number')
                ->get(['id', 'batch_id', 'quantity'])
                ->map(fn ($s) => [
                    'batch_id' => $s->batch_id,
                    'batch_number' => $s->batch?->batch_number,
                    'quantity' => (float) $s->quantity,
                ])->values();
        });

        if (!$withEditData) {
            return $sale;
        }

        $branchId = $sale->branch_id ?: session('current_branch_id');

        $sale->items->transform(function ($item) use ($branchId, $sale) {
            $product = $item->product;
            $itemQty = (float) $item->quantity;
            $availableQty = 0;
            $batches = collect();

            if ($product) {
                if ($product->track_stock) {
                    $masterStock = MasterProductStock::getOrCreateForProduct($product->id, $branchId);
                    $availableQty = (float) $masterStock->available_quantity;
                    if (in_array($sale->status, Sale::LIVE_STATUSES, true)) {
                        $availableQty += $itemQty;
                    }
                }

                if ($product->lot_batch_tracking) {
                    $selectedBatchId = $item->batch_id;
                    $batches = ProductBatch::where('product_id', $product->id)
                        ->where(function ($query) use ($selectedBatchId) {
                            // Offer only sellable (unexpired) batches; the
                            // item's own batch stays visible so the UI can
                            // display the current selection — re-submitting an
                            // expired batch is rejected server-side.
                            $query->where(function ($q) {
                                $q->where('current_quantity', '>', 0);
                                BatchExpiryPolicy::scopeSellable($q);
                            });
                            if ($selectedBatchId) {
                                $query->orWhere('id', $selectedBatchId);
                            }
                        })
                        ->orderByRaw('expiry_date IS NULL')
                        ->orderBy('expiry_date', 'asc')
                        ->get(['id', 'batch_number', 'expiry_date', 'current_quantity', 'unit_cost'])
                        ->map(function ($batch) use ($selectedBatchId, $sale, $itemQty) {
                            $currentQty = (float) $batch->current_quantity;
                            if (in_array($sale->status, Sale::LIVE_STATUSES, true) && $selectedBatchId && (int) $batch->id === (int) $selectedBatchId) {
                                $currentQty += $itemQty;
                            }

                            return [
                                'id' => $batch->id,
                                'batch_number' => $batch->batch_number,
                                'expiry_date' => $batch->expiry_date?->format('Y-m-d'),
                                'current_quantity' => $currentQty,
                                'unit_cost' => (float) $batch->unit_cost,
                            ];
                        })
                        ->values();

                    if ($selectedBatchId) {
                        $selectedBatch = $batches->firstWhere('id', (int) $selectedBatchId);
                        if ($selectedBatch) {
                            $availableQty = (float) $selectedBatch['current_quantity'];
                        }
                    }
                }
            }

            $item->setAttribute('available_qty', $availableQty);
            $item->setAttribute('batches', $batches);

            return $item;
        });

        return $sale;
    }

    private function logAudit(string $action, ?Sale $sale, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $sale?->company_id ?? session('current_company_id'),
            'branch_id' => $sale?->branch_id ?? session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'sale',
            'action' => $action,
            'subject_type' => 'Sale',
            'subject_id' => $sale?->id,
            'subject_name' => $subjectName ?? ($sale?->invoice_no ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $sale?->invoice_no),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown sale';

        return match ($action) {
            'created' => "Created sale \"{$name}\"",
            'updated' => "Updated sale \"{$name}\"",
            'completed_sale_edited' => "Edited completed sale \"{$name}\" after payment",
            'deleted' => "Deleted sale \"{$name}\"",
            default => "{$action} sale \"{$name}\"",
        };
    }
}
