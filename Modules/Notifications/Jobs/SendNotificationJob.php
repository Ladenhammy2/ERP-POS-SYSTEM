<?php

namespace Modules\Notifications\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Services\DispatchService;

class SendNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    /** Wait between attempts — an angry gateway shouldn't be hammered. */
    public function backoff(): int
    {
        return 60;
    }

    public function __construct(public int $logId)
    {
        // Trigger call sites fire inside DB::transaction — defer delivery
        // until the surrounding transaction commits so a rollback never
        // sends a phantom notification (and the ntf_logs row exists).
        // ($afterCommit is provided by the Queueable trait.)
        $this->afterCommit = true;
    }

    public function handle(): void
    {
        $log = NtfLog::withoutGlobalScopes()->find($this->logId);

        if (! $log || $log->status !== 'queued') {
            return; // already sent / resend in flight
        }

        app(DispatchService::class)->deliver($log);
    }

    /**
     * Transport-level failure (worker crash, timeout) — deliver() handles
     * gateway errors itself, so reaching failed() means something worse.
     * Leave a mark so security alerts that died silently get noticed.
     */
    public function failed(\Throwable $e): void
    {
        try {
            $log = NtfLog::withoutGlobalScopes()->find($this->logId);
            if ($log && $log->status === 'queued') {
                $log->update([
                    'status' => 'failed',
                    'error_message' => 'Job failed: ' . substr($e->getMessage(), 0, 400),
                ]);
            }
        } catch (\Throwable $ignored) {
        }
    }
}
