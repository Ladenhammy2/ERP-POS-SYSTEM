<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Http\Requests\POSbot\ProductImportRequest;
use App\Services\POSbot\ProductImportService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductImportController extends Controller
{
    public function __construct(private ProductImportService $service)
    {
    }

    /**
     * Download a sample CSV template with v1 headers.
     */
    public function template(): StreamedResponse
    {
        $headers = ProductImportService::TEMPLATE_HEADERS;
        $filename = 'product-import-template.csv';

        return response()->streamDownload(function () use ($headers) {
            $handle = fopen('php://output', 'w');
            // Add BOM for Excel compatibility with UTF-8.
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $headers);
            // Add one example row to guide users.
            fputcsv($handle, [
                'Sample Product', 'PRD-0001', '', 'physical', 'Beverages', 'Coca-Cola', 'Bottle',
                'Sample description', '10.00', '20', '12.00', '15', '11.50', 'standard',
                'no', 'yes', '5', '20', 'Main Supplier', 'SUP-001', 'Standard Warranty',
                'yes', 'no', 'no', 'none', 'yes',
            ]);
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv;charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    /**
     * Validate rows without persisting.
     */
    public function preview(ProductImportRequest $request): JsonResponse
    {
        try {
            $rows = $this->service->readRows($request->file('file'), $request->shouldUseHeader());
            $summary = $this->service->preview($rows);
        } catch (\Throwable $e) {
            return $this->importFailure($e);
        }

        return response()->json([
            'message' => __('Preview completed'),
            'summary' => $summary,
        ]);
    }

    /**
     * Create-only bulk product import.
     */
    public function import(ProductImportRequest $request): JsonResponse
    {
        try {
            $rows = $this->service->readRows($request->file('file'), $request->shouldUseHeader());

            // SA-12 — EnforceSubscription can only pre-check "already at
            // cap"; a bulk file must be bounded against actual headroom or
            // one import blows past the package's product limit.
            $gate = app()->bound('superadmin.gating') ? app('superadmin.gating') : null;
            $headroom = $gate?->limitHeadroom((int) session('current_company_id'), 'product');
            if ($headroom !== null && count($rows) > $headroom) {
                return response()->json([
                    'message' => __('Your package allows :p1 more product(s); this file has ', ['p1' => $headroom]).count($rows)." row(s). Remove rows or upgrade your subscription.",
                    'code' => 'package_limit_reached',
                    'resource' => 'product',
                ], 402);
            }

            $summary = $this->service->import($rows, $request->skipErrors());
        } catch (\Throwable $e) {
            return $this->importFailure($e);
        }

        $status = $summary['failed'] > 0 && $summary['created'] === 0 ? 422 : 200;

        // Build a user-friendly message. When nothing was created, include
        // the first error reason so the user understands why it failed.
        if ($summary['created'] > 0) {
            $message = "Import completed: {$summary['created']} product(s) created.";
            if ($summary['failed'] > 0) {
                $message .= " {$summary['failed']} row(s) had errors.";
            }
        } elseif (!empty($summary['errors'])) {
            $firstError = $summary['errors'][0];
            $message = !empty($summary['rolled_back'])
                ? "Import rolled back — no products were created. Row {$firstError['row']}: {$firstError['message']}"
                : $firstError['message'];
        } else {
            $message = 'No products were created.';
        }

        return response()->json([
            'message' => $message,
            'summary' => $summary,
        ], $status);
    }

    /**
     * ImportFileGuard's RuntimeExceptions carry client-safe wording —
     * everything else (PhpSpreadsheet internals, DB errors) is masked to
     * a generic message and logged, never echoed raw.
     */
    private function importFailure(\Throwable $e): JsonResponse
    {
        if (! $e instanceof \RuntimeException) {
            \Illuminate\Support\Facades\Log::warning('Product import failed', [
                'exception' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'message' => __('Failed to read the uploaded file: ') . ($e instanceof \RuntimeException
                ? $e->getMessage()
                : __('the file is invalid or unreadable.')),
        ], 422);
    }
}
