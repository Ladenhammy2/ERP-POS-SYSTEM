<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalesReturn;
use App\Models\POSbot\Customer;
use App\Models\Company;
use App\Services\POSbot\SalesReturnService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Support\TableParams;

class SalesReturnController extends Controller
{
    public function __construct(
        protected SalesReturnService $returnService,
    ) {}

    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function salesReturnExportColumns(): array
    {
        return [
            ['key' => 'return_number', 'label' => __('Return No.')],
            ['key' => 'original_sale.invoice_no', 'label' => __('Original Invoice')],
            ['key' => 'customer.name', 'label' => __('Customer')],
            ['key' => 'branch.name', 'label' => __('Branch'), 'value' => fn ($row) => $row->branch->name ?? 'Company-level'],
            ['key' => 'return_date', 'label' => __('Return Date'), 'format' => 'date'],
            ['key' => 'return_total', 'label' => __('Return Total'), 'format' => 'money'],
            ['key' => 'refund_amount', 'label' => __('Refund'), 'format' => 'money'],
            ['key' => 'refund_method', 'label' => __('Refund Method')],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'creator.name', 'label' => __('Added By')],
            ['key' => 'created_at', 'label' => __('Added On'), 'format' => 'datetime'],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = SalesReturn::query()
            ->with([
                'originalSale:id,invoice_no,grand_total,amount_paid',
                'customer:id,name,code,phone',
                'branch:id,name,code',
                'creator:id,name',
                'refund:id,sales_return_id,refund_no,amount,payment_method',
            ]);

        if ($request->has('sale_id')) {
            $query->where('original_sale_id', $request->integer('sale_id'));
        }

        if ($request->has('customer_id')) {
            $query->where('customer_id', $request->integer('customer_id'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->string('status'));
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

        $dateFrom = $request->get('date_from') ?: $request->get('from_date');
        if ($dateFrom) {
            $query->whereDate('return_date', '>=', $dateFrom);
        }

        $dateTo = $request->get('date_to') ?: $request->get('to_date');
        if ($dateTo) {
            $query->whereDate('return_date', '<=', $dateTo);
        }

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->where(function ($q) use ($search) {
                $q->where('return_number', 'like', "%{$search}%")
                  ->orWhereHas('originalSale', function ($sq) use ($search) {
                      $sq->where('invoice_no', 'like', "%{$search}%");
                  })
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                  });
            });
        }

        $this->applySort($query, $request, [
            'return_number' => 'sales_returns.return_number',
            'return_date' => 'sales_returns.return_date',
            'return_total' => 'sales_returns.return_total',
            'refund_amount' => 'sales_returns.refund_amount',
            'status' => 'sales_returns.status',
            'created_at' => 'sales_returns.created_at',
        ], 'sales_returns.id', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->salesReturnExportColumns(), 'sales-returns', 'Sales Returns')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 50);
        $returns = $query->paginate($perPage);

        return response()->json($returns);
    }

    public function show(SalesReturn $salesReturn): JsonResponse
    {
        $salesReturn->load([
            'items.product:id,name,sku,barcode',
            'items.batch:id,batch_number,expiry_date',
            'items.originalSaleItem:id,sale_id,quantity,unit_price',
            'originalSale:id,invoice_no,grand_total,amount_paid,balance_due,sale_date,total_returned_amount,status,payment_status',
            'originalSale.customer:id,name,code,phone',
            'customer:id,name,code,phone',
            'branch:id,name,code',
            'creator:id,name',
            'refund',
        ]);

        return response()->json(['data' => $salesReturn]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($existing = \App\Support\Idempotent::existing(SalesReturn::class, $request)) {
            return $this->storeResponse($existing, true);
        }

        $validated = $request->validate([
            \App\Support\Idempotent::FIELD => \App\Support\Idempotent::rule(),
            'sale_id' => ['required', \App\Support\TenantRule::exists('sales')],
            'return_date' => ['required', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', \App\Support\TenantRule::existsForParent('sale_items', 'sales', 'sale_id')],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.condition' => ['required', 'in:RESALABLE,DAMAGED,DEFECTIVE,EXPIRED,OTHER'],
            'reason' => ['required', 'in:CUSTOMER_RETURN,DAMAGED,WRONG_PRODUCT,DEFECTIVE,WRONG_SIZE,OTHER'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'refund_method' => ['nullable', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED,STORE_CREDIT'],
            'payment_account_id' => ['nullable', \App\Support\AccountingPoster::paymentAccountRule()],
            'refund_reference_no' => ['nullable', 'string', 'max:255'],
        ]);

        // The refund journal lands on the ORIGINAL sale's branch — the
        // payout till must match it (or be company-level), checked here
        // rather than mid-transaction at the journal gate.
        $subjectBranch = \App\Models\POSbot\Sale::whereKey((int) $validated['sale_id'])->value('branch_id');
        \App\Support\AccountingPoster::assertPaymentAccountForBranch(
            $validated['payment_account_id'] ?? null,
            $subjectBranch === null ? null : (int) $subjectBranch
        );

        try {
            $salesReturn = \App\Support\Idempotent::run(
                $request,
                SalesReturn::class,
                fn () => $this->returnService->processReturn($validated)
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (! $salesReturn->wasRecentlyCreated) {
            return $this->storeResponse($salesReturn, true);
        }

        app(\App\Support\NotificationDispatcher::class)->trigger('sale_return', $salesReturn);

        return $this->storeResponse($salesReturn, false);
    }

    private function storeResponse(SalesReturn $salesReturn, bool $replayed): JsonResponse
    {
        $salesReturn->loadMissing(['originalSale', 'items', 'refund']);
        $sale = $salesReturn->originalSale;

        return response()->json([
            'message' => __('Sales return processed successfully'),
            'replayed' => $replayed,
            'data' => [
                'id' => $salesReturn->id,
                'return_number' => $salesReturn->return_number,
                'original_sale_invoice' => $sale->invoice_no,
                'return_total' => (float) $salesReturn->return_total,
                'original_sale_total' => (float) $sale->grand_total,
                'net_sale_total' => (float) $sale->grand_total - (float) $salesReturn->return_total,
                'original_paid' => (float) $sale->amount_paid,
                'new_due' => (float) $salesReturn->new_due,
                'refund_required' => (float) $salesReturn->refund_amount,
                'refund_method' => $salesReturn->refund_method,
                'sale_status' => $sale->fresh()->status,
                'total_returned_amount' => (float) $sale->fresh()->total_returned_amount,
                'payment_status' => $sale->fresh()->payment_status,
                'items' => $salesReturn->items,
                'refund' => $salesReturn->refund,
            ],
        ], 201);
    }

    /**
     * Settle a PENDING (non-cash) refund — the money actually left now.
     * Optionally pin the payout account/reference; the journal posts
     * Dr Refunds Payable / Cr tender via the accounting bridge.
     */
    public function markRefundPaid(Request $request, \App\Models\POSbot\SaleRefund $saleRefund): JsonResponse
    {
        $saleRefund->loadMissing('salesReturn:id,status');

        if (! $saleRefund->salesReturn || $saleRefund->salesReturn->status !== 'COMPLETED') {
            return response()->json([
                'message' => __('This refund is no longer active.'),
            ], 422);
        }

        if ($saleRefund->status !== 'PENDING') {
            return response()->json([
                'message' => __('This refund has already been settled.'),
            ], 422);
        }

        $validated = $request->validate([
            'payment_account_id' => ['nullable', \App\Support\AccountingPoster::paymentAccountRule(), \App\Support\AccountingPoster::paymentAccountBranchRule($saleRefund->branch_id === null ? null : (int) $saleRefund->branch_id)],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'paid_at' => ['nullable', 'date'],
        ]);

        if (! empty($validated['paid_at'])) {
            \App\Support\BackdatePolicy::assert($validated['paid_at'], 'refund payout date');
        }

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($saleRefund, $validated) {
                // Lock before the status flip — two clerks clicking
                // "mark paid" must not double-pay the journal.
                $locked = \App\Models\POSbot\SaleRefund::lockForUpdate()->findOrFail($saleRefund->id);
                if ($locked->status !== 'PENDING') {
                    throw new \DomainException('This refund has already been settled.');
                }

                if (array_key_exists('payment_account_id', $validated)) {
                    $locked->payment_account_id = $validated['payment_account_id'];
                }
                if (! empty($validated['reference_no'])) {
                    $locked->reference_no = $validated['reference_no'];
                }

                $locked->status = 'PAID';
                $locked->paid_at = $validated['paid_at'] ?? now();
                $locked->save();

                app(\App\Support\AccountingPoster::class)->postSaleRefundSettlement($locked);
            });
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => __('Refund marked as paid.'),
            'data' => $saleRefund->fresh(),
        ]);
    }

    public function cancel(SalesReturn $salesReturn): JsonResponse
    {
        if ($salesReturn->status !== 'COMPLETED') {
            return response()->json([
                'message' => __('Only completed returns can be cancelled.'),
            ], 422);
        }

        try {
            $salesReturn = $this->returnService->cancelReturn($salesReturn);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => __('Sales return cancelled successfully. Stock and refund reversed.'),
            'data' => $salesReturn,
        ]);
    }

    public function returnable(Sale $sale): JsonResponse
    {
        if (!in_array($sale->status, ['COMPLETED', 'PARTIALLY_RETURNED'], true)) {
            return response()->json([
                'message' => __('This sale cannot be returned. Current status: :p1', ['p1' => $sale->status]),
            ], 422);
        }

        $sale->load(['customer:id,name,code,phone,credit_balance', 'branch:id,name,code']);

        $items = $this->returnService->getReturnableQuantities($sale);

        return response()->json([
            'data' => [
                'sale' => $sale,
                'items' => $items,
            ],
        ]);
    }

    public function pdf(SalesReturn $salesReturn)
    {
        $salesReturn->load([
            'items.product:id,name,sku,barcode',
            'items.batch:id,batch_number,expiry_date',
            'originalSale:id,invoice_no,grand_total,amount_paid,sale_date',
            'customer:id,name,code,phone',
            'branch:id,name,code',
            'creator:id,name',
            'refund',
        ]);

        $company = Company::find($salesReturn->company_id);
        $branding = $this->resolveCompanyBranding($company);
        $currencyCode = $company?->default_currency_code ?: '';
        $precision = (int) ($company?->default_currency_precision ?? 2);

        // A return that settles as credit rather than a payout is a credit
        // note in accounting terms — the PDF titles itself accordingly.
        $isCreditNote = $salesReturn->refund_amount > 0
            && in_array($salesReturn->refund_method ?? '', ['STORE_CREDIT'], true);

        $pdf = Pdf::loadView('sales-returns.pdf', [
            'salesReturn' => $salesReturn,
            'company' => $company,
            'logoBase64' => $branding['logoBase64'],
            'logoMime' => $branding['logoMime'],
            'letterheadBase64' => $branding['letterheadBase64'],
            'letterheadMime' => $branding['letterheadMime'],
            'currencyCode' => $currencyCode,
            'precision' => $precision,
            'docTitle' => $isCreditNote ? 'Credit Note' : 'Sales Return',
            'docSubtitle' => $isCreditNote ? 'Store Credit Issued' : 'Return Receipt',
        ]);

        return $pdf->stream(($isCreditNote ? 'credit-note-' : 'return-') . $salesReturn->return_number . '.pdf');
    }

    private function resolveCompanyBranding(?Company $company): array
    {
        $logoBase64 = null;
        $logoMime = 'image/png';
        $letterheadBase64 = null;
        $letterheadMime = 'image/png';

        if ($company) {
            [$logoBase64, $logoMime] = $this->loadBrandingAsset(
                $company->getAttributes()['logo_path'] ?? null,
                'logos',
                $logoMime,
            );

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
}
