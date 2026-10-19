<?php

namespace Modules\Notifications\Support;

/**
 * Renders the daily sales summary as a styled, email-client-safe HTML
 * document — table layout + inline styles only (Outlook/Gmail safe).
 *
 * The chart is referenced as <img src="cid:daily-chart">; EmailChannel
 * embeds the matching PNG part at send time.
 */
class DailySummaryEmail
{
    public const CHART_CID = 'daily-chart';

    /**
     * @param  array  $r  report data from DailySalesSummaryCommand
     */
    public static function render(array $r): string
    {
        $money = fn ($v) => htmlspecialchars($r['currency'] ?? '')
            .' '.number_format((float) $v, (int) ($r['precision'] ?? 2));
        $e = fn ($v) => htmlspecialchars((string) $v);

        $kpis = [
            ['label' => 'Sales Total', 'value' => $money($r['sales_total'] ?? 0), 'color' => '#4f46e5'],
            ['label' => 'Collected', 'value' => $money($r['payments_total'] ?? 0), 'color' => '#059669'],
            ['label' => 'Due', 'value' => $money($r['due_total'] ?? 0), 'color' => '#d97706'],
            ['label' => 'Orders', 'value' => number_format((float) ($r['sales_count'] ?? 0)), 'color' => '#0284c7'],
        ];

        $kpiCells = '';
        foreach ($kpis as $k) {
            $kpiCells .= '<td width="25%" style="padding:6px;">'
                .'<table width="100%" cellpadding="0" cellspacing="0" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;">'
                .'<tr><td style="padding:12px 10px;text-align:center;">'
                .'<div style="font-size:11px;color:#64748b;text-transform:uppercase;letter-spacing:.5px;">'.$k['label'].'</div>'
                .'<div style="font-size:16px;font-weight:700;color:'.$k['color'].';margin-top:4px;">'.$k['value'].'</div>'
                .'</td></tr></table></td>';
        }

        // P&L table rows
        $pnlRow = function (string $label, string $value, bool $strong = false, string $color = '#0f172a') {
            $weight = $strong ? 'font-weight:700;' : '';
            $border = $strong ? 'border-top:2px solid #cbd5e1;' : 'border-top:1px solid #e2e8f0;';

            return '<tr>'
                .'<td style="padding:8px 4px;'.$border.$weight.'font-size:13px;color:#475569;">'.$label.'</td>'
                .'<td align="right" style="padding:8px 4px;'.$border.$weight.'font-size:13px;color:'.$color.';">'.$value.'</td>'
                .'</tr>';
        };

        $netProfit = (float) ($r['net_profit'] ?? 0);
        $npColor = $netProfit >= 0 ? '#059669' : '#dc2626';
        $pnl = $pnlRow('Net Revenue', $money($r['net_revenue'] ?? 0))
            .$pnlRow('Cost of Goods Sold', '− '.$money($r['cogs'] ?? 0))
            .$pnlRow('Gross Profit ('.number_format((float) ($r['gross_margin'] ?? 0), 1).'%)', $money($r['gross_profit'] ?? 0), true)
            .$pnlRow('Operating Expenses', '− '.$money($r['expenses_total'] ?? 0))
            .$pnlRow('Net Profit ('.number_format((float) ($r['net_margin'] ?? 0), 1).'%)', $money($netProfit), true, $npColor);

        // Expense category breakdown
        $expRows = '';
        foreach (array_slice($r['expense_groups'] ?? [], 0, 6) as $g) {
            $expRows .= '<tr>'
                .'<td style="padding:5px 4px;font-size:12px;color:#475569;border-top:1px solid #f1f5f9;">'.$e($g['label']).'</td>'
                .'<td align="right" style="padding:5px 4px;font-size:12px;color:#0f172a;border-top:1px solid #f1f5f9;">'.$money($g['total']).'</td>'
                .'</tr>';
        }
        $expenseBlock = '';
        if ($expRows !== '') {
            $expenseBlock = '<div style="font-size:12px;font-weight:700;color:#334155;margin:18px 0 4px;">Expenses — top categories</div>'
                .'<table width="100%" cellpadding="0" cellspacing="0">'.$expRows.'</table>';
        }

        // Top items
        $itemRows = '';
        foreach (($r['top_items'] ?? []) as $i => $it) {
            $itemRows .= '<tr>'
                .'<td style="padding:5px 4px;font-size:12px;color:#475569;border-top:1px solid #f1f5f9;">'
                .($i + 1).'. '.$e($it['name']).'</td>'
                .'<td align="right" style="padding:5px 4px;font-size:12px;color:#64748b;border-top:1px solid #f1f5f9;">×'.number_format((float) $it['qty']).'</td>'
                .'</tr>';
        }
        $itemsBlock = '';
        if ($itemRows !== '') {
            $itemsBlock = '<div style="font-size:12px;font-weight:700;color:#334155;margin:18px 0 4px;">Top selling items</div>'
                .'<table width="100%" cellpadding="0" cellspacing="0">'.$itemRows.'</table>';
        }

        $chartBlock = '<img src="cid:'.self::CHART_CID.'" width="580" alt="Hourly sales chart" '
            .'style="display:block;width:100%;max-width:580px;border:1px solid #e2e8f0;border-radius:10px;margin-top:6px;">';

        return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:24px 8px;">'
            .'<tr><td align="center">'
            .'<table role="presentation" width="620" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;">'

            // Header
            .'<tr><td style="background:#4f46e5;padding:20px 24px;">'
            .'<div style="font-size:11px;color:#c7d2fe;text-transform:uppercase;letter-spacing:1px;">'.$e($r['company_name'] ?? '').'</div>'
            .'<div style="font-size:20px;font-weight:700;color:#ffffff;margin-top:2px;">Daily Sales Summary</div>'
            .'<div style="font-size:12px;color:#e0e7ff;margin-top:2px;">'.$e($r['summary_date'] ?? '').'</div>'
            .'</td></tr>'

            // KPI cards
            .'<tr><td style="padding:14px 16px 4px;"><table width="100%" cellpadding="0" cellspacing="0"><tr>'.$kpiCells.'</tr></table></td></tr>'

            // Chart
            .'<tr><td style="padding:10px 16px;">'
            .'<div style="font-size:13px;font-weight:700;color:#334155;margin:6px 0 6px;">Sales by hour — paid · partial · due</div>'
            .$chartBlock
            .'</td></tr>'

            // P&L
            .'<tr><td style="padding:6px 16px 4px;">'
            .'<div style="font-size:13px;font-weight:700;color:#334155;margin:8px 0 4px;">Profit &amp; Loss</div>'
            .'<table width="100%" cellpadding="0" cellspacing="0">'.$pnl.'</table>'
            .$expenseBlock
            .$itemsBlock
            .'</td></tr>'

            // Footer
            .'<tr><td style="padding:16px 24px;border-top:1px solid #e2e8f0;margin-top:10px;">'
            .'<div style="font-size:11px;color:#94a3b8;">Generated automatically by '.$e(config('app.name', 'Sehacore'))
            .' — figures are company-scoped and shown in '.$e($r['currency'] ?? 'the default currency').'.</div>'
            .'</td></tr>'

            .'</table></td></tr></table></body></html>';
    }
}
