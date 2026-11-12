<?php

namespace Modules\Superadmin\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

/**
 * Generic queued mail for communicator broadcasts and subscription
 * warnings. QUEUE_CONNECTION=sync sends inline in dev; the Windows
 * scheduler task drains the database queue in production.
 */
class SendEmail implements ShouldQueue
{
    // scope-exempt: platform mailer — no tenant data.

    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Bound the retry envelope — a dead SMTP endpoint must not hold a
     * queued communicator blast hostage forever (Laravel's default is
     * unlimited attempts on sync-failed jobs under some drivers).
     */
    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        public string $email,
        public string $subject,
        public string $body,
        public ?string $htmlBody = null,
    ) {}

    public function handle(): void
    {
        if ($this->htmlBody !== null) {
            Mail::html($this->htmlBody, function ($message) {
                $message->to($this->email)->subject($this->subject);
            });
            return;
        }

        Mail::raw($this->body, function ($message) {
            $message->to($this->email)->subject($this->subject);
        });
    }
}
