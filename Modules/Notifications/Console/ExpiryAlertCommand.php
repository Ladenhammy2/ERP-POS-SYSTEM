<?php

namespace Modules\Notifications\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Services\DispatchService;

/**
 * Scheduled batch-expiry alert — runs hourly via the module provider's
 * schedule registration; each company's `expiry_alert_schedule` setting
 * ('daily'|'weekly'|'off') + `expiry_alert_days` window decide whether
 * this run notifies. Alerts cover batches expiring inside the window
 * AND already-expired batches still holding stock (write-off candidates).
 */
class ExpiryAlertCommand extends Command
{
    protected $signature = 'notifications:expiry-alerts';

    protected $description = 'Send batch expiry alerts to internal recipients for each company';

    public function handle(DispatchService $dispatch): int
    {
        if (! Schema::hasTable('product_batches')
            || ! Schema::hasTable('ntf_templates') || ! Schema::hasTable('ntf_settings')) {
            return self::SUCCESS;
        }

        $companyIds = NtfTemplate::withoutGlobalScopes()
            ->where('template_for', 'expiry_alert')
            ->where('is_active', true)
            ->pluck('company_id');

        foreach ($companyIds as $companyId) {
            $settings = NtfSetting::forCompany($companyId);

            if (! $this->shouldRun($settings)) {
                continue;
            }

            $company = DB::table('companies')->where('id', $companyId)->first();
            $timezone = $company?->timezone ?: config('app.timezone', 'UTC');
            $today = now($timezone)->toDateString();
            $windowDays = max(1, (int) ($settings->expiry_alert_days ?? 30));
            $threshold = now($timezone)->addDays($windowDays)->toDateString();

            // Expiring within the window — includes already-expired rows
            // (expiry_date < today) so dead stock stays visible until
            // written off.
            $rows = DB::table('product_batches')
                ->leftJoin('products', 'products.id', '=', 'product_batches.product_id')
                ->leftJoin('branches', 'branches.id', '=', 'product_batches.branch_id')
                ->where('product_batches.company_id', $companyId)
                ->whereNotNull('product_batches.expiry_date')
                ->where('product_batches.expiry_date', '<=', $threshold)
                ->where('product_batches.current_quantity', '>', 0)
                ->select(
                    'product_batches.id', 'product_batches.batch_number',
                    'product_batches.expiry_date', 'product_batches.current_quantity',
                    'products.name as product_name', 'products.sku',
                    'branches.name as branch_name'
                )
                ->orderBy('product_batches.expiry_date')
                ->limit(50)
                ->get();

            if ($rows->isEmpty()) {
                continue;
            }

            $expiredCount = $rows->filter(fn ($r) => $r->expiry_date < $today)->count();

            // Fatigue control: an unchanged batch set alerts at most once
            // per day — re-alerting until write-off/sell-through is how
            // staff learn to mute the alerts that matter. A changed set
            // (new batch in window, batch sold out / written off) always
            // sends.
            $hash = md5(implode(',', $rows->pluck('id')->sort()->values()->all())
                . '|' . $rows->count());
            $state = $settings->expiry_alert_state ?? [];

            if (($state['hash'] ?? null) === $hash
                && isset($state['sent_at'])
                && \Carbon\Carbon::parse($state['sent_at'])->isToday()) {
                continue;
            }

            $daysLeft = fn ($r) => (int) now($timezone)->startOfDay()->diffInDays($r->expiry_date, false);
            $badge = fn ($r) => ($d = $daysLeft($r)) < 0 ? 'EXPIRED' : ($d === 0 ? 'today' : $d.'d');

            $tableRows = $rows->map(fn ($r, $i) => '<tr>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;text-align:right;">'.($i + 1).'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;">'.e($r->product_name ?? '—').'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;">'.e($r->batch_number).'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;">'.e($r->branch_name ?? 'Head Office').'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;">'.e($r->expiry_date).'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;text-align:right;">'.number_format((float) $r->current_quantity, 2).'</td>'
                .'<td style="padding:4px 8px;border:1px solid #ddd;text-align:right;">'.e($badge($r)).'</td>'
                .'</tr>')->implode('');

            $batchesList = $rows->map(fn ($r, $i) => ($i + 1).'. '.($r->product_name ?? '—')
                .' ('.($r->sku ?? '').') — batch '.$r->batch_number
                .' × '.rtrim(rtrim(number_format((float) $r->current_quantity, 2), '0'), '.')
                .' — expires '.$r->expiry_date.' ('.$badge($r).')'
            )->implode("\n");

            $dispatch->triggerSystem('expiry_alert', $companyId, [
                'batch_count' => $rows->count(),
                'expired_count' => $expiredCount,
                'expiry_days' => $windowDays,
                'batches_list' => $batchesList,
                'batches_table' => '<table style="border-collapse:collapse;width:100%;">'
                    .'<tr><th style="padding:4px 8px;border:1px solid #ddd;text-align:right;">#</th>'
                    .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:left;">Product</th>'
                    .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:left;">Batch</th>'
                    .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:left;">Branch</th>'
                    .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:left;">Expiry</th>'
                    .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:right;">Qty</th>'
                    .'<th style="padding:4px 8px;border:1px solid #ddd;text-align:right;">In</th></tr>'
                    .$tableRows.'</table>',
                'items' => $rows->map(fn ($r) => [
                    'name' => ($r->product_name ?? '—').' — batch '.$r->batch_number,
                    'qty' => (float) $r->current_quantity,
                    'total' => null,
                ])->all(),
            ]);

            $settings->update(['expiry_alert_state' => ['hash' => $hash, 'sent_at' => now()->toIso8601String()]]);

            $this->info(__('Company :id: expiry alert dispatched (:count batches, :expired expired).', ['id' => $companyId, 'count' => $rows->count(), 'expired' => $expiredCount]));
        }

        return self::SUCCESS;
    }

    private function shouldRun(NtfSetting $settings): bool
    {
        $atSummaryHour = now()->format('H') === substr($settings->daily_summary_time ?? '21:00', 0, 2);

        return match ($settings->expiry_alert_schedule ?? 'daily') {
            'off' => false,
            'hourly' => true, // dedupe hash below caps repeats at once/day
            'weekly' => now()->isMonday() && $atSummaryHour,
            default => $atSummaryHour, // 'daily'
        };
    }
}
