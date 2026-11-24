<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Tax Report (POS Reports → Tax tab) — the assistant reads the SAME
 * endpoint the page does (`GET /api/tax-reports`): the liability
 * summary (output tax on sales, input tax on purchases, NET PAYABLE)
 * plus the per-tax-rate breakdown table.
 *
 * Semantics the model must explain correctly:
 *   - OUTPUT tax = item tax + order-level tax on LIVE sales
 *     (COMPLETED / PARTIALLY_RETURNED / FULLY_RETURNED), minus the tax
 *     carried by COMPLETED sales returns — returned goods reduce the
 *     liability. Draft/held sales never count.
 *   - INPUT tax = item tax + order-level tax on RECEIVED purchase
 *     orders (PARTIALLY_RECEIVED / FULLY_RECEIVED) — the recoverable
 *     credit. POs merely ordered/pending contribute nothing.
 *   - NET PAYABLE = output − input; positive means the company owes
 *     the tax authority, negative means a credit/refund position.
 *   - The date range filters each document on ITS OWN date: sale_date
 *     for sales, order_date for purchases, return_date for returns —
 *     the same document can land in different months across reports.
 */
trait TaxReportTools
{
    private const TAX_REPORT_TOOLS = [
        'tax_report' => [
            'description' => 'The Tax Report — output VAT collected on sales (item tax + order-level tax, minus tax on sales returns) vs input tax paid on received purchases, and the NET PAYABLE balance, plus the per-tax-rate breakdown. Filter by date range and location. Answers "how much VAT do we owe", "tax collected vs tax paid", "net tax payable this quarter", "which tax rate collected most".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters each document on its own date (sale / order / return date)'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'pos_reports.tax',
            'handler' => 't_tax_report',
        ],
    ];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_tax_report(array $a): array
    {
        [$params, $err] = $this->taxReportParams($a);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\TaxReportController::class)
            ->index(Request::create('/api/tax-reports', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'];
        $s = $d['summary'];

        $out = [
            'summary' => 'Output tax ' . number_format($s['output_tax'], 2) . " on {$s['sales_count']} live sale(s)"
                . ' (item ' . number_format($s['output_item_tax'], 2) . ' + order-level ' . number_format($s['output_order_tax'], 2)
                . ' − returned ' . number_format($s['returned_tax'], 2) . ');'
                . ' input tax ' . number_format($s['input_tax'], 2) . " on {$s['purchase_count']} received purchase(s)"
                . ' → net payable ' . number_format($s['net_payable'], 2)
                . ($s['net_payable'] < 0 ? ' (credit position — input tax exceeds output)' : '') . '.',
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Output Tax (sales)', 'value' => number_format($s['output_tax'], 2)],
                ['kpi' => '— Item tax on sales', 'value' => number_format($s['output_item_tax'], 2)],
                ['kpi' => '— Order-level tax on sales', 'value' => number_format($s['output_order_tax'], 2)],
                ['kpi' => '— Tax on sales returns', 'value' => number_format($s['returned_tax'], 2)],
                ['kpi' => 'Input Tax (received purchases)', 'value' => number_format($s['input_tax'], 2)],
                ['kpi' => '— Item tax on purchases', 'value' => number_format($s['input_item_tax'], 2)],
                ['kpi' => '— Order-level tax on purchases', 'value' => number_format($s['input_order_tax'], 2)],
                ['kpi' => 'Net Tax Payable', 'value' => number_format($s['net_payable'], 2)],
                ['kpi' => 'Live Sales / Received POs', 'value' => "{$s['sales_count']} / {$s['purchase_count']}"],
            ]),
            'data' => $this->posTranslateDeep($d),
        ];

        $rows = collect($d['by_rate'] ?? [])->map(fn ($r) => [
            'rate_name' => $r['name'],
            'rate' => $r['rate'] !== null ? rtrim(rtrim(number_format((float) $r['rate'], 2), '0'), '.') . '%' : '—',
            'output' => (float) $r['output_tax'],
            'input' => (float) $r['input_tax'],
            'net' => (float) $r['net'],
        ])->all();
        if ($rows) {
            $out['table_by_rate'] = self::tbl(
                [$this->col('rate_name', 'Tax rate'), $this->col('rate', 'Rate'),
                    $this->col('output', 'Output Tax', 'currency'), $this->col('input', 'Input Tax', 'currency'),
                    $this->col('net', 'Net', 'currency')],
                $rows
            );
        }
        return $out;
    }

    // =====================================================================
    // Filter mapping
    // =====================================================================

    private function taxReportParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        return [$params, null];
    }
}
