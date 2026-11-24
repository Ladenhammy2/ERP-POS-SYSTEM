<?php

namespace App\Console\Commands;

use App\Models\HRMbot\DocumentAuditLog;
use App\Models\HRMbot\EmployeeDocument;
use App\Notifications\DocumentReviewedNotification;
use Illuminate\Console\Command;

/**
 * Daily document lifecycle sweep — the single place expiry transitions and
 * reminders are computed (pages compute the same dates read-only for display).
 *
 *  - approved doc whose current version is past expiry_date → status 'expired',
 *    audited, owner notified.
 *  - approved doc inside its type's warning window → one 'expiry_reminder'
 *    audit row per version + owner notified (deduped, so re-runs are cheap).
 */
class SweepEmployeeDocumentsCommand extends Command
{
    protected $signature = 'documents:sweep';
    protected $description = 'Expire documents past their date and send per-version expiry reminders.';

    public function handle(): int
    {
        $today = now()->startOfDay();
        $expired = 0;
        $reminded = 0;

        EmployeeDocument::with(['documentType', 'currentVersion', 'employee.user'])
            ->where('status', 'approved')
            ->whereHas('currentVersion', fn ($q) => $q->whereNotNull('expiry_date'))
            ->chunkById(200, function ($docs) use ($today, &$expired, &$reminded) {
                foreach ($docs as $doc) {
                    $version = $doc->currentVersion;
                    $days = (int) $today->diffInDays($version->expiry_date, false);

                    if ($days < 0) {
                        $doc->update(['status' => 'expired']);
                        DocumentAuditLog::create([
                            'company_id' => $doc->company_id,
                            'branch_id' => $doc->branch_id,
                            'employee_document_id' => $doc->id,
                            'document_version_id' => $version->id,
                            'user_id' => null,
                            'action' => 'expired',
                            'old_status' => 'approved',
                            'new_status' => 'expired',
                            'reason' => 'Expired ' . $version->expiry_date->toDateString(),
                        ]);
                        $doc->employee?->user?->notify(new DocumentReviewedNotification($doc, 'expired'));
                        $expired++;
                        continue;
                    }

                    $window = (int) ($doc->documentType?->expiry_warning_days ?? 30);
                    if ($days <= $window) {
                        $alreadySent = DocumentAuditLog::where('document_version_id', $version->id)
                            ->where('action', 'expiry_reminder')->exists();
                        if ($alreadySent) {
                            continue;
                        }
                        DocumentAuditLog::create([
                            'company_id' => $doc->company_id,
                            'branch_id' => $doc->branch_id,
                            'employee_document_id' => $doc->id,
                            'document_version_id' => $version->id,
                            'user_id' => null,
                            'action' => 'expiry_reminder',
                            'reason' => "{$days} day(s) to expiry ({$version->expiry_date->toDateString()})",
                        ]);
                        $doc->employee?->user?->notify(new DocumentReviewedNotification($doc, 'expiring', "{$days} day(s) remaining"));
                        $reminded++;
                    }
                }
            });

        $this->info(__('documents:sweep — :p1 expired, :p2 reminder(s) sent.', ['p1' => $expired, 'p2' => $reminded]));
        return self::SUCCESS;
    }
}
