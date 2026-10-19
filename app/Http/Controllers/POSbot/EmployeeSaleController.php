<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Sale;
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
            ['key' => 'invoice_no', 'label' => 'Invoice No'],
            ['key' => 'sale_date', 'label' => 'Date', 'format' => 'date'],
            ['key' => 'customer.name', 'label' => 'Customer'],
            ['key' => 'payment_status', 'label' => 'Payment Status'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'grand_total', 'label' => 'Total', 'format' => 'money'],
            ['key' => 'amount_paid', 'label' => 'Paid', 'format' => 'money'],
            ['key' => 'balance_due', 'label' => 'Due', 'format' => 'money'],
            ['key' => 'created_at', 'label' => 'Added On', 'format' => 'datetime'],
        ];
    }

    /**
     * Sales assigned to the logged-in user as the sales person.
     * Read-only self-service view for the employee portal.
     */
    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = Sale::query()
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

        $perPage = TableParams::perPage($request, 50);
        $sales = $query->paginate($perPage);

        return response()->json($sales);
    }

    public function show($id): JsonResponse
    {
        $sale = Sale::where('sales_person_id', Auth::id())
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
            return response()->json(['message' => 'Sale not found.'], 404);
        }

        return response()->json(['data' => $sale]);
    }

    public function pdf($id)
    {
        $sale = Sale::where('sales_person_id', Auth::id())
            ->where('id', $id)
            ->first();

        if (!$sale) {
            return response()->json(['message' => 'Sale not found.'], 404);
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

        $logoBase64 = null;
        $logoMime = 'image/png';
        if ($company) {
            $rawLogoPath = $company->getAttributes()['logo_path'] ?? null;
            if ($rawLogoPath) {
                $relativePath = $rawLogoPath;
                if (filter_var($relativePath, FILTER_VALIDATE_URL)) {
                    $relativePath = parse_url($relativePath, PHP_URL_PATH) ?: $relativePath;
                }
                $relativePath = ltrim($relativePath, '/');
                $relativePath = preg_replace('#^storage/#', '', $relativePath);
                $relativePath = preg_replace('#^public/#', '', $relativePath);

                $fullPath = public_path($relativePath);
                if (!file_exists($fullPath)) {
                    $fullPath = storage_path('app/public/' . $relativePath);
                }

                if (file_exists($fullPath)) {
                    $logoBase64 = base64_encode(file_get_contents($fullPath));
                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    $detectedMime = finfo_file($finfo, $fullPath);
                    finfo_close($finfo);
                    if ($detectedMime) {
                        $logoMime = $detectedMime;
                    }
                }
            }
        }

        $pdf = Pdf::loadView('sales.pdf', [
            'sale' => $sale,
            'company' => $company,
            'logoBase64' => $logoBase64,
            'logoMime' => $logoMime,
        ]);

        return $pdf->stream("invoice-{$sale->invoice_no}.pdf");
    }
}
