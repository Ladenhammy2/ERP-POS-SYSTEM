<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Sale;
use App\Models\HRMbot\Employee;
use App\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Support\TableParams;

class EmployeeSaleController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function saleExportColumns(): array
    {
        return [
            ['key' => 'invoice_no', 'label' => __('Invoice No')],
            ['key' => 'sale_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'customer.name', 'label' => __('Customer')],
            ['key' => 'payment_status', 'label' => __('Payment Status')],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'grand_total', 'label' => __('Total'), 'format' => 'money'],
            ['key' => 'amount_paid', 'label' => __('Paid'), 'format' => 'money'],
            ['key' => 'balance_due', 'label' => 'Due', 'format' => 'money'],
            ['key' => 'created_at', 'label' => __('Added On'), 'format' => 'datetime'],
        ];
    }

    /**
     * Full portal lockout: when an employee record exists for this user it
     * must be active — sellers without an HR record are unaffected.
     */
    private function assertEmployeeActive(): void
    {
        $employee = Employee::withoutGlobalScope('branch')->where('user_id', Auth::id())->first();
        abort_if($employee && $employee->status !== 'active', 403,
            'Your employee record is inactive. Please contact HR.');
    }

    /**
     * Sales assigned to the logged-in user as the sales person.
     * Read-only self-service view for the employee portal.
     */
    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $this->assertEmployeeActive();

        $request->validate([
            'status' => ['nullable', 'string', 'max:50'],
            'payment_status' => ['nullable', 'string', 'max:50'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable'],
        ]);

        $query = Sale::query()
            ->withoutGlobalScope('branch')
            ->where('sales_person_id', Auth::id())
            ->with(['customer:id,name,code,phone', 'salesPerson:id,name', 'items:id,sale_id,product_id,quantity,line_total']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        if ($request->filled('branch_id')) {
            \App\Support\BranchScope::assertCanAccess($request->branch_id);
            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('date_from')) {
            $query->where('sale_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('sale_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_no', 'like', "%{$search}%")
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
            'created_at' => 'sales.created_at',
        ]);

        if ($resp = $this->maybeExport($request, $query, $this->saleExportColumns(), 'my-sales', 'My Sales')) {
            return $resp;
        }

        // 'all' is not honoured here — an unbounded page is a
        // self-service DoS vector; everything else stays capped at 200.
        $perPage = $request->input('per_page') === 'all'
            ? 200
            : TableParams::perPage($request, 50, 200);
        $sales = $query->paginate($perPage);

        return response()->json($sales);
    }

    public function show($id): JsonResponse
    {
        $this->assertEmployeeActive();

        $sale = Sale::withoutGlobalScope('branch')->where('sales_person_id', Auth::id())
            ->where('id', $id)
            ->with([
                'customer',
                'branch:id,name,code',
                'creator:id,name',
                'salesPerson:id,name',
                'items.product:id,name,sku,barcode',
                'items.batch:id,batch_number,expiry_date',
                'payments.creator:id,name',
            ])
            ->first();

        if (!$sale) {
            return response()->json(['message' => __('Sale not found.')], 404);
        }

        return response()->json(['data' => $sale]);
    }

    public function pdf($id)
    {
        $this->assertEmployeeActive();

        $sale = Sale::withoutGlobalScope('branch')->where('sales_person_id', Auth::id())
            ->where('id', $id)
            ->first();

        if (!$sale) {
            return response()->json(['message' => __('Sale not found.')], 404);
        }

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

        [$logoBase64, $logoMime] = $this->loadBrandingAsset(
            $company ? ($company->getAttributes()['logo_path'] ?? null) : null,
            'logos',
            'image/png',
        );

        $pdf = Pdf::loadView('sales.pdf', [
            'sale' => $sale,
            'company' => $company,
            'logoBase64' => $logoBase64,
            'logoMime' => $logoMime,
        ]);

        return $pdf->stream("invoice-{$sale->invoice_no}.pdf")
            ->header('Cache-Control', 'no-store, private');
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
