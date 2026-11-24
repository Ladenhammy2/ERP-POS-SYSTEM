<?php

namespace Modules\Notifications\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Services\DispatchService;

/**
 * Scheduled low-stock alert — runs hourly via the module provider's
 * schedule registration; each company's `low_stock_schedule` setting
 * ('hourly'|'daily'|'weekly'|'off') decides whether this run notifies.
 */
class LowStockAlertCommand extends Command
{
    protected $signature = 'notifications:low-stock';

    protected $description = 'Send low-stock alerts to internal recipients for each company';

    public function handle(DispatchService $dispatch): int
    {
        if (! Schema::hasTable('products') || ! Schema::hasTable('master_product_stocks')
            || ! Schema::hasTable('ntf_templates') || ! Schema::hasTable('ntf_settings')) {
            return self::SUCCESS;
        }

        $companyIds = NtfTemplate::withoutGlobalScopes()
            ->where('template_for', 'low_stock_alert')
            ->where('is_active', true)
            ->pluck('company_id');

        foreach ($companyIds as $companyId) {
            $settings = NtfSetting::forCompany($companyId);

            if (! $this->shouldRun($settings)) {
                continue;
            }

            $rows = DB::table('products')
                ->whereNull('products.deleted_at')
                ->leftJoin('master_product_stocks', 'products.id', '=', 'master_product_stocks.product_id')
                ->where('products.company_id', $companyId)
                ->where('products.track_stock', true)
                ->where('products.is_active', true)
                ->whereNotNull('products.reorder_level')
                ->where('products.reorder_level', '>', 0)
                ->select('products.name', 'products.sku', 'products.reorder_level',
                    DB::raw('COALESCE(SUM(master_product_stocks.quantity), 0) as on_hand'))
                ->groupBy('products.id', 'products.name', 'products.sku', 'products.reorder_level')
                ->havingRaw('COALESCE(SUM(master_product_stocks.quantity), 0) <= MAX(products.reorder_level)')
                ->orderBy('products.name')
                ->limit(50)
                ->get();

            if ($rows->isEmpty()) {
                continue;
            }

            // Fatigue control: on the 'hourly' schedule, an unchanged set of
            // low-stock products alerts at most once per day — re-alerting
            // hourly until restock is how staff learn to disable alerts
            // entirely (and stock-theft warnings die with the noise). A
            // changed set (new items crossed, items resolved) always sends.
            $productIds = $rows->pluck('sku')->sort()->values()->all();
            $hash = md5(implode(',', $productIds));
            $state = $settings->low_stock_state ?? [];

            if (($settings->low_stock_schedule ?? 'hourly') === 'hourly'
                && ($state['hash'] ?? null) === $hash
                && isset($state['sent_at'])
                && \Carbon\Carbon::parse($state['sent_at'])->isToday()) {
                continue;
            }

            $tableRows = $rows->map(fn ($r, $i) => '<tr>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;text-align:right;">'.($i + 1).'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;">'.e($r->name).'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;">'.e($r->sku).'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;text-align:right;">'.number_format((float) $r->on_hand, 2).'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;text-align:right;">'.number_format((float) $r->reorder_level, 2).'</td>'
                .'</tr>')->implode('');

            // Plain-text product lines for SMS / WhatsApp / in-app bodies:
            // "1. Paracetamol (PCM-1) — in stock: 0 (reorder at 5)"
            $productsList = $rows->map(fn ($r, $i) => ($i + 1).'. '.$r->name.' ('.$r->sku.') — in stock: '
                .rtrim(rtrim(number_format((float) $r->on_hand, 2), '0'), '.')
                .' (reorder at '.rtrim(rtrim(number_format((float) $r->reorder_level, 2), '0'), '.').')'
            )->implode("\n");

            $dispatch->triggerSystem('low_stock_alert', $companyId, [
                'product_count' => $rows->count(),
                'products_list' => $productsList,
                'products_table' => '<table style="border-collapse:collapse;width:100%;">'
                    .'<tr><th style="padding:4px 8px;border:1px solid #ddd;text-align:right;">#</th>'
                    .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:left;">Product</th>'
                    .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:left;">SKU</th>'
                    .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:right;">On Hand</th>'
                    .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:right;">Reorder Level</th></tr>'
                    .$tableRows.'</table>',
                'items' => $rows->map(fn ($r) => [
                    'name' => $r->name.' ('.$r->sku.')',
                    'qty' => (float) $r->on_hand,
                    'total' => (float) $r->reorder_level,
                ])->all(),
            ]);

            $settings->update(['low_stock_state' => ['hash' => $hash, 'sent_at' => now()->toIso8601String()]]);

            $this->info(__('Company :id: low-stock alert dispatched (:count products).', ['id' => $companyId, 'count' => $rows->count()]));
        }

        return self::SUCCESS;
    }

    private function shouldRun(NtfSetting $settings): bool
    {
        $atSummaryHour = now()->format('H') === substr($settings->daily_summary_time ?? '21:00', 0, 2);

        return match ($settings->low_stock_schedule) {
            'off' => false,
            'daily' => $atSummaryHour,
            'weekly' => now()->isMonday() && $atSummaryHour,
            default => true, // 'hourly'
        };
    }
}
