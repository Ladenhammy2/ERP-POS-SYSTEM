<?php

namespace Modules\Notifications\Support;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Proforma;
use App\Models\POSbot\Quotation;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SalesReturn;
use App\Services\POSbot\CustomerLedgerService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Log;
use Modules\Notifications\Models\NtfLog;

/**
 * Renders the source document's PDF for email attachments.
 *
 * Reuses the same blade views the POS controllers stream from
 * (sales.pdf, quotations.pdf, ...) so the attachment matches what
 * the user would download. Returns null for document types that
 * have no PDF view (purchase orders, payments, internal triggers).
 */
class DocumentPdf
{
    /**
     * @return array{filename:string, binary:string}|null
     */
    public static function forLog(NtfLog $log): ?array
    {
        try {
            $model = $log->notifiable;

            if (! $model) {
                return null;
            }

            $pdf = match (true) {
                $model instanceof SalePayment => self::paymentReceipt($model),
                $model instanceof Customer => self::customerStatement($model, $log),
                $model instanceof Sale => self::saleInvoice($model),
                $model instanceof SalesReturn => self::salesReturn($model),
                $model instanceof Quotation => self::document($model, 'quotations.pdf', 'quotation', 'quote_number'),
                $model instanceof Proforma => self::document($model, 'proformas.pdf', 'proforma', 'proforma_number'),
                default => null,
            };

            return $pdf;
        } catch (\Throwable $e) {
            Log::warning('Notifications: document PDF failed', [
                'log' => $log->id, 'error' => $e->getMessage(),
            ]);

            return null; // attachment is best-effort — never block the email
        }
    }

    private static function saleInvoice(Sale $sale): array
    {
        $sale->loadMissing([
            'customer', 'branch:id,name,code', 'creator:id,name',
            'salesPerson:id,name', 'items.product:id,name,sku,barcode',
            'items.batch:id,batch_number,expiry_date', 'payments',
        ]);

        $company = Company::find($sale->company_id);

        $binary = Pdf::loadView('sales.pdf', array_merge([
            'sale' => $sale, 'company' => $company,
        ], self::docMeta($company)))->output();

        return ['filename' => "invoice-{$sale->invoice_no}.pdf", 'binary' => $binary];
    }

    private static function paymentReceipt(SalePayment $payment): array
    {
        $payment->loadMissing([
            'sale.customer', 'sale.branch:id,name,code',
            'branch:id,name,code', 'creator:id,name',
        ]);

        // paymentAccount lives in the Accounting module — skip if absent.
        if (class_exists(\Modules\Accounting\Models\Account::class)) {
            $payment->loadMissing('paymentAccount:id,name,account_number');
        }

        $company = Company::find($payment->company_id);

        $binary = Pdf::loadView('sale-payments.receipt', array_merge([
            'payment' => $payment, 'company' => $company,
        ], self::docMeta($company)))->output();

        return ['filename' => "receipt-{$payment->payment_no}.pdf", 'binary' => $binary];
    }

    private static function salesReturn(SalesReturn $return): array
    {
        $return->loadMissing([
            'items.product:id,name,sku,barcode', 'items.batch:id,batch_number,expiry_date',
            'originalSale:id,invoice_no,grand_total,amount_paid,sale_date',
            'customer:id,name,code,phone', 'branch:id,name,code', 'creator:id,name', 'refund',
        ]);

        $company = Company::find($return->company_id);

        $binary = Pdf::loadView('sales-returns.pdf', array_merge([
            'salesReturn' => $return, 'company' => $company,
        ], self::docMeta($company)))->output();

        return ['filename' => "return-{$return->return_number}.pdf", 'binary' => $binary];
    }

    private static function document($doc, string $view, string $viewKey, string $numberField): array
    {
        $doc->loadMissing([
            'customer', 'branch:id,name,code', 'creator:id,name',
            'salesPerson:id,name', 'items.product:id,name,sku,barcode,track_stock',
        ]);

        $company = Company::find($doc->company_id);
        $branchId = $doc->branch_id ?: null;

        $doc->items->transform(function ($item) use ($branchId) {
            $product = $item->product;
            $availableQty = 0;
            if ($product && $product->track_stock) {
                try {
                    $availableQty = (float) MasterProductStock::getOrCreateForProduct($product->id, $branchId)->available_quantity;
                } catch (\Throwable) {
                    $availableQty = 0;
                }
            }
            $item->available_qty = $availableQty;
            $item->out_of_stock = $product && $product->track_stock && $availableQty <= 0;

            return $item;
        });

        $binary = Pdf::loadView($view, array_merge([
            $viewKey => $doc, 'company' => $company,
        ], self::docMeta($company)))->output();

        return ['filename' => "{$viewKey}-{$doc->{$numberField}}.pdf", 'binary' => $binary];
    }

    /**
     * Monthly statement-of-account — the same reports.customer-ledger view
     * the Customer Reports download streams. The period lives on the log
     * payload (set by DispatchService when the trigger fired).
     */
    private static function customerStatement(Customer $customer, NtfLog $log): ?array
    {
        $from = $log->payload['statement_from'] ?? null;
        $to = $log->payload['statement_to'] ?? null;

        if (! $from || ! $to) {
            return null;
        }

        $company = Company::find($customer->company_id);
        $data = app(CustomerLedgerService::class)->reportLedger($customer, $from, $to);

        $binary = Pdf::loadView('reports.customer-ledger', array_merge([
            'company' => $company,
            'customer' => $customer,
            'dateFrom' => $from,
            'dateTo' => $to,
            'openingBalance' => $data['opening_balance'],
            'closingBalance' => $data['closing_balance'],
            'totalDebit' => $data['total_debit'],
            'totalCredit' => $data['total_credit'],
            'totalInvoiceAmount' => $data['total_invoice_amount'],
            'totalPaidAmount' => $data['total_paid_amount'],
            'advanceBalance' => $data['advance_balance'],
            'balanceDue' => $data['balance_due'],
            'entries' => $data['entries'],
        ], self::docMeta($company)))->setPaper('a4', 'portrait')->output();

        return ['filename' => "statement-{$customer->code}-{$from}.pdf", 'binary' => $binary];
    }

    private static function docMeta(?Company $company): array
    {
        return array_merge(self::branding($company), [
            'currencyCode' => $company?->default_currency_code ?: '',
            'precision' => (int) ($company?->default_currency_precision ?? 2),
        ]);
    }

    /**
     * Same base64 branding resolution the POS controllers use, so the
     * attached document renders with the company logo/letterhead.
     */
    private static function branding(?Company $company): array
    {
        $out = [
            'logoBase64' => null, 'logoMime' => 'image/png',
            'letterheadBase64' => null, 'letterheadMime' => 'image/png',
        ];

        if (! $company) {
            return $out;
        }

        [$out['logoBase64'], $out['logoMime']] = self::asset($company->getAttributes()['logo_path'] ?? null, 'logos', $out['logoMime']);
        [$out['letterheadBase64'], $out['letterheadMime']] = self::asset($company->getAttributes()['letterhead_path'] ?? null, 'letterheads', $out['letterheadMime']);

        return $out;
    }

    private static function asset(?string $rawPath, string $folder, string $defaultMime): array
    {
        if (! $rawPath) {
            return [null, $defaultMime];
        }

        $path = $rawPath;
        if (str_starts_with($path, '//')) {
            $path = 'https:'.$path;
        }
        if (filter_var($path, FILTER_VALIDATE_URL)) {
            $path = parse_url($path, PHP_URL_PATH) ?: $path;
        }

        if (preg_match('#(?:^|/)storage/'.preg_quote($folder, '#').'/(.+)$#', $path, $m)
            || preg_match('#(?:^|/)'.preg_quote($folder, '#').'/(.+)$#', $path, $m)) {
            $path = $folder.'/'.$m[1];
        } else {
            $path = ltrim($path, '/');
            $path = preg_replace('#^storage/#', '', $path);
            $path = preg_replace('#^public/#', '', $path);
        }

        // NTF-07 — the DB column is normally server-minted, but a crafted
        // "logos/../../config/app.php" must never be base64'd into an
        // outbound PDF: confine to the designated folder, both in the
        // path text and after realpath (symlinks, junctions).
        if (str_contains($path, '..') || ! str_starts_with($path, $folder.'/')) {
            return [null, $defaultMime];
        }

        $roots = array_filter(array_map('realpath', [
            public_path($folder),
            storage_path('app/public/'.$folder),
        ]));

        foreach ([public_path($path), storage_path('app/public/'.$path)] as $candidate) {
            $real = realpath($candidate);
            if ($real === false || ! is_file($real)) {
                continue;
            }

            $normalized = str_replace('\\', '/', $real).'/';
            foreach ($roots as $root) {
                if (str_starts_with($normalized, str_replace('\\', '/', $root).'/')) {
                    return [
                        base64_encode(file_get_contents($real)),
                        mime_content_type($real) ?: $defaultMime,
                    ];
                }
            }
        }

        return [null, $defaultMime];
    }
}
