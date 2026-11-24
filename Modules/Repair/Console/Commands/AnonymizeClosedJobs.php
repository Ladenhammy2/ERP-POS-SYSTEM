<?php

namespace Modules\Repair\Console\Commands;

use App\Models\HRMbot\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Repair\Models\RepDevice;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Models\RepSetting;

/**
 * R20 — data retention: anonymize customer-identifying fields on job
 * sheets that have been closed longer than the company's
 * `data_retention_days` (0 = keep forever, the default).
 *
 * What is removed: the cleartext serial/IMEI (the SHA-256 hash stays, so
 * flag and duplicate checks keep working) and the encrypted device
 * password. What is kept: the job, invoice, parts, deposits and every
 * audit row — financial and dispute evidence is never touched.
 *
 * Idempotent and rerunnable: `anonymized_at` marks processed rows.
 */
class AnonymizeClosedJobs extends Command
{
    protected $signature = 'repair:anonymize-jobs {--company= : Limit the run to one company id}';

    protected $description = 'Anonymize serial/IMEI and device credentials on long-closed repair jobs';

    public function handle(): int
    {
        $only = $this->option('company') ? (int) $this->option('company') : null;
        $companies = RepSetting::withoutGlobalScopes()
            ->where('data_retention_days', '>', 0)
            ->when($only, fn ($q) => $q->where('company_id', $only))
            ->get(['company_id', 'data_retention_days']);

        foreach ($companies as $setting) {
            $cutoff = now()->subDays((int) $setting->data_retention_days);

            $count = DB::transaction(function () use ($setting, $cutoff) {
                $jobs = RepJobSheet::withoutGlobalScopes()
                    ->where('company_id', $setting->company_id)
                    ->whereNull('anonymized_at')
                    ->where('updated_at', '<', $cutoff)
                    // Closed jobs only — an open repair still needs its data.
                    ->whereHas('status', fn ($q) => $q->withoutGlobalScopes()->where('rep_statuses.is_terminal', true))
                    // A device still under warranty keeps its serial — the
                    // hash alone can't prove a claim at the counter.
                    ->where(fn ($q) => $q->whereNull('warranty_until')->orWhere('warranty_until', '<', now()->toDateString()))
                    // Unpaid invoices stay fully identifiable for collection.
                    ->where(fn ($q) => $q->whereNull('sale_id')->orWhereDoesntHave('sale',
                        fn ($s) => $s->withoutGlobalScopes()->whereNull('deleted_at')->where('balance_due', '>', 0.0001)))
                    ->with('status:id,is_terminal')
                    ->get();

                foreach ($jobs as $job) {
                    $deviceId = $job->device_id;
                    $job->update([
                        'serial_imei' => null,
                        // Rows predating the hash column get one now so flag
                        // and duplicate checks keep working after erasure.
                        'serial_imei_hash' => $job->serial_imei_hash ?: \Modules\Repair\Support\RepairSerial::hash($job->serial_imei),
                        'device_password' => null,
                        'anonymized_at' => now(),
                    ]);

                    // The reusable device row carries the same serial —
                    // clear it when no non-anonymized job still needs it.
                    if ($deviceId) {
                        $stillNeeded = RepJobSheet::withoutGlobalScopes()
                            ->where('company_id', $setting->company_id)
                            ->where('device_id', $deviceId)
                            ->whereNull('anonymized_at')
                            ->whereNull('deleted_at')
                            ->exists();
                        if (! $stillNeeded) {
                            RepDevice::withoutGlobalScopes()
                                ->where('company_id', $setting->company_id)
                                ->whereKey($deviceId)
                                ->update(['serial_imei' => null]);
                        }
                    }
                }

                if ($jobs->isNotEmpty()) {
                    AuditLog::create([
                        'company_id' => $setting->company_id,
                        'branch_id' => null,
                        'user_id' => null,
                        'module' => 'repair',
                        'action' => 'retention_anonymized',
                        'subject_type' => 'JobSheet',
                        'subject_id' => null,
                        'subject_name' => null,
                        'description' => "Retention anonymized {$jobs->count()} closed job sheet(s)",
                        'new_values' => [
                            'count' => $jobs->count(),
                            'retention_days' => (int) $setting->data_retention_days,
                            'job_sheet_ids' => $jobs->pluck('id')->all(),
                        ],
                    ]);
                }

                return $jobs->count();
            });

            if ($count > 0) {
                $this->info(__('Company :company: anonymized :count job sheet(s).', ['company' => $setting->company_id, 'count' => $count]));
            }
        }

        return self::SUCCESS;
    }
}
