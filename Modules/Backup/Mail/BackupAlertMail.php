<?php

namespace Modules\Backup\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Ops alert for backup trouble — failures, disabled schedules, config holes.
 * A real Mailable (not Mail::raw) so Mail::fake() can assert it in tests.
 */
class BackupAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $alertSubject,
        public string $alertBody,
    ) {}

    public function build(): static
    {
        return $this->subject($this->alertSubject)
            ->html(
                '<p><strong>'.e($this->alertSubject)."</strong></p>"
                .'<pre style="font-family:monospace;white-space:pre-wrap">'
                .e($this->alertBody).'</pre>'
            );
    }
}
