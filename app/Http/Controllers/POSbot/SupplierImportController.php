<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Http\Requests\POSbot\SupplierImportRequest;
use App\Services\POSbot\SupplierImportService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupplierImportController extends Controller
{
    public function __construct(private SupplierImportService $service)
    {
    }

    public function template(): StreamedResponse
    {
        $headers = SupplierImportService::TEMPLATE_HEADERS;
        $filename = 'supplier-import-template.csv';

        return response()->streamDownload(function () use ($headers) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $headers);
            fputcsv($handle, [
                'Sample Supplier', 'SP-0001', 'business', 'Jane Smith', 'supplier@example.com', '+1 555-0200', '',
                'https://example.com', '', '', '123 Warehouse Road', 'New York', 'NY', '10001', 'USA', '0',
                'Sample Bank', '1234567890', '7', 'Net 30', 'Sample note', 'yes',
            ]);
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv;charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    public function preview(SupplierImportRequest $request): JsonResponse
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

    public function import(SupplierImportRequest $request): JsonResponse
    {
        try {
            $rows = $this->service->readRows($request->file('file'), $request->shouldUseHeader());
            $summary = $this->service->import($rows, $request->skipErrors());
        } catch (\Throwable $e) {
            return $this->importFailure($e);
        }

        $status = $summary['failed'] > 0 && $summary['created'] === 0 ? 422 : 200;

        if ($summary['created'] > 0) {
            $message = "Import completed: {$summary['created']} supplier(s) created.";
            if ($summary['failed'] > 0) {
                $message .= " {$summary['failed']} row(s) had errors.";
            }
        } elseif (!empty($summary['errors'])) {
            $message = $summary['errors'][0]['message'];
        } else {
            $message = 'No suppliers were created.';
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
            \Illuminate\Support\Facades\Log::warning('Supplier import failed', [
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
