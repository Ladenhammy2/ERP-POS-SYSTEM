<?php

namespace Modules\Notifications\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data-minimization sweep: delivery-log metadata (channel, recipient,
 * trigger, status, actor) is a business record worth keeping; the full
 * message bodies and document payloads are customer PII + financials
 * that don't need the same retention. Bodies older than the retention
 * window are stripped — the audit value survives, the data doesn't.
 *
 * Retention: NTF_LOG_BODY_RETENTION_DAYS env, default 365 days.
 * Scheduled monthly by the module provider.
 */
class PurgeLogsCommand extends Command
{
    // scope-exempt: retention sweep — strips aged log bodies uniformly; exposes nothing.

    protected $signature = 'notifications:purge-logs
                            {--days= : Override the retention window in days}';

    protected $description = 'Strip message bodies and payloads from aged delivery logs (metadata is retained)';

    public function handle(): int
    {
        if (! Schema::hasTable('ntf_logs')) {
            return self::SUCCESS;
        }

        $days = (int) ($this->option('days') ?: config('notifications.log_body_retention_days', 365));
        $cutoff = now()->subDays($days);

        $stripped = DB::table('ntf_logs')
            ->where('created_at', '<', $cutoff)
            ->where(function ($q) {
                $q->whereNotNull('message_body')->orWhereNotNull('payload');
            })
            ->update([
                'message_body' => null,
                'payload' => null,
            ]);

        $this->info(__('Purged message bodies/payloads from :count log row(s) older than :days days.', ['count' => $stripped, 'days' => $days]));

        return self::SUCCESS;
    }
}
