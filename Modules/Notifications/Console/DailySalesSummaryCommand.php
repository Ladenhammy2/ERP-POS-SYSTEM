<?php

namespace Modules\Notifications\Console;

use App\Models\Company;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Services\DispatchService;
use Modules\Notifications\Support\DailySummaryEmail;

/**
 * Daily sales summary — runs hourly; each company's `daily_summary_time`
 * decides which hour actually dispatches.
 *
 * The email body is a fully-rendered HTML report (KPI cards, hourly
 * paid/partial/due line chart, P&L, expenses); the plain {tags} below
 * still feed the in-app/push/SMS template bodies.
 */
class DailySalesSummaryCommand extends Command
{
    protected $signature = 'notifications:daily-summary {--force : Dispatch now, ignoring each company\'s daily_summary_time}';

    protected $description = 'Send the daily sales summary notification for each company';

    public function handle(DispatchService $dispatch): int
    {
        if (! Schema::hasTable('sales') || ! Schema::hasTable('ntf_templates')
            || ! Schema::hasTable('ntf_settings')) {
            return self::SUCCESS;
        }

        $companyIds = NtfTemplate::withoutGlobalScopes()
            ->where('template_for', 'daily_sales_summary')
            ->where('is_active', true)
            ->pluck('company_id');

        foreach ($companyIds as $companyId) {
            $settings = NtfSetting::forCompany($companyId);

            if (! $this->option('force')
                && now()->format('H') !== substr($settings->daily_summary_time ?? '21:00', 0, 2)) {
                continue;
            }

            $company = Company::withoutGlobalScopes()->find($companyId);
            $tz = $company->timezone ?: config('app.timezone', 'UTC');
            $appTz = config('app.timezone', 'UTC');
            $today = now($tz)->toDateString();
            $dateFormat = $company->date_format ?: 'd/m/Y';
            $summaryDate = Carbon::parse($today)->format($dateFormat);
            $currency = $company->default_currency_code ?: '';
            $precision = (int) ($company->default_currency_precision ?? 2);

            // ── Sales totals (business day = sale_date) ─────────────
            $sales = DB::table('sales')
                ->where('company_id', $companyId)
                ->whereDate('sale_date', $today)
                ->whereNull('deleted_at')
                ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(grand_total),0) as total,
                             COALESCE(SUM(balance_due),0) as due,
                             COALESCE(SUM(shipping_charges),0) as shipping')
                ->first();

            $payments = Schema::hasTable('sale_payments')
                ? (float) DB::table('sale_payments')
                    ->where('company_id', $companyId)
                    ->whereDate('payment_date', $today)
                    ->sum('amount')
                : 0.0;

            // ── Hourly series (paid / partial / due) ────────────────
            // sale_date is a date — the hour bucket comes from created_at,
            // converted into the company's timezone.
            $paid = array_fill(0, 24, 0.0);
            $partial = array_fill(0, 24, 0.0);
            $due = array_fill(0, 24, 0.0);
            $rows = DB::table('sales')
                ->where('company_id', $companyId)
                ->whereDate('sale_date', $today)
                ->whereNull('deleted_at')
                ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                ->get(['created_at', 'payment_status', 'grand_total']);
            foreach ($rows as $row) {
                $hour = (int) Carbon::parse($row->created_at, $appTz)->setTimezone($tz)->hour;
                if ($row->payment_status === 'PAID') {
                    $paid[$hour] += (float) $row->grand_total;
                } elseif ($row->payment_status === 'PARTIALLY_PAID') {
                    $partial[$hour] += (float) $row->grand_total;
                } else {
                    $due[$hour] += (float) $row->grand_total;
                }
            }
            $chart = [
                'title' => __('Sales by hour'),
                'subtitle' => $summaryDate.' ('.$tz.')',
                'labels' => array_map(fn ($h) => sprintf('%02d:00', $h), range(0, 23)),
                'series' => [
                    ['name' => __('Paid'), 'color' => '#059669', 'data' => $paid],
                    ['name' => __('Partial'), 'color' => '#d97706', 'data' => $partial],
                    ['name' => __('Due'), 'color' => '#dc2626', 'data' => $due],
                ],
            ];

            // ── P&L (same formula as ProfitLossReportController) ────
            $netRevenue = 0.0;
            $cogs = 0.0;
            if (Schema::hasTable('sale_items')) {
                $itemTotals = DB::table('sale_items')
                    ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
                    ->where('sales.company_id', $companyId)
                    ->whereDate('sales.sale_date', $today)
                    ->whereNull('sales.deleted_at')
                    ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                    ->selectRaw('COALESCE(SUM(sale_items.net_base),0) as revenue,
                                 COALESCE(SUM(sale_items.quantity * sale_items.unit_cost),0) as cogs')
                    ->first();
                $netRevenue = (float) $itemTotals->revenue;
                $cogs = (float) $itemTotals->cogs;
            }

            $shipping = (float) $sales->shipping;
            $revenueSubtotal = $netRevenue + $shipping;
            $grossProfit = $revenueSubtotal - $cogs;

            // ── Expenses ────────────────────────────────────────────
            $expensesTotal = 0.0;
            $expensesCount = 0;
            $expenseGroups = [];
            if (Schema::hasTable('expenses')) {
                $expQuery = DB::table('expenses')
                    ->where('company_id', $companyId)
                    ->whereDate('expense_date', $today)
                    ->whereNull('deleted_at')
                    ->whereNotIn('status', ['CANCELLED', 'REJECTED']);
                $expensesTotal = (float) (clone $expQuery)->sum('amount');
                $expensesCount = (int) (clone $expQuery)->count();
                $expenseGroups = (clone $expQuery)
                    ->select('category', DB::raw('SUM(amount) as total'))
                    ->groupBy('category')
                    ->orderByDesc('total')
                    ->get()
                    ->map(fn ($g) => ['label' => ucfirst($g->category ?: 'Other'), 'total' => (float) $g->total])
                    ->all();
            }

            $netProfit = $grossProfit - $expensesTotal;

            // ── Top items ───────────────────────────────────────────
            $topItems = Schema::hasTable('sale_items')
                ? DB::table('sale_items')
                    ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
                    ->join('products', 'sale_items.product_id', '=', 'products.id')
                    ->where('sales.company_id', $companyId)
                    ->whereDate('sales.sale_date', $today)
                    ->whereNull('sales.deleted_at')
                    ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                    ->select('products.name', DB::raw('SUM(sale_items.quantity) as qty'))
                    ->groupBy('products.id', 'products.name')
                    ->orderByDesc('qty')
                    ->limit(5)
                    ->get()
                : collect();

            $report = [
                'company_name' => $company->name ?? '',
                'summary_date' => $summaryDate,
                'currency' => $currency,
                'precision' => $precision,
                'sales_total' => (float) $sales->total,
                'sales_count' => (int) $sales->cnt,
                'payments_total' => $payments,
                'due_total' => (float) $sales->due,
                'net_revenue' => $revenueSubtotal,
                'cogs' => $cogs,
                'gross_profit' => $grossProfit,
                'gross_margin' => $revenueSubtotal > 0 ? round($grossProfit / $revenueSubtotal * 100, 2) : 0,
                'expenses_total' => $expensesTotal,
                'expenses_count' => $expensesCount,
                'net_profit' => $netProfit,
                'net_margin' => $revenueSubtotal > 0 ? round($netProfit / $revenueSubtotal * 100, 2) : 0,
                'expense_groups' => $expenseGroups,
                'top_items' => $topItems->map(fn ($i) => [
                    'name' => $i->name,
                    'qty' => (float) $i->qty,
                ])->all(),
            ];

            $dispatch->triggerSystem('daily_sales_summary', $companyId, [
                'summary_date' => $summaryDate,
                'sales_total' => number_format((float) $sales->total, $precision),
                'sales_count' => (int) $sales->cnt,
                'payments_total' => number_format($payments, $precision),
                'top_items' => $topItems->map(fn ($i) => $i->name.' x'.number_format((float) $i->qty, 0))->implode(', '),
                'email_html' => DailySummaryEmail::render($report),
                'chart' => $chart,
            ]);

            $this->info(__('Company :id: daily summary dispatched.', ['id' => $companyId]));
        }

        return self::SUCCESS;
    }
}
