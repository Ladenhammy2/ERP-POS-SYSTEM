<?php

namespace Modules\Superadmin\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Modules\Superadmin\Http\Controllers\MySubscriptionController;
use Modules\Superadmin\Models\SaPayment;

/**
 * SA-11 — payment-proof garbage collection.
 *
 * Two surfaces:
 *  1. Dead-row proofs: files still on disk whose payment row no longer
 *     needs them — rejected payments past the retention window (kept
 *     briefly so a tenant can be told WHY the proof failed).
 *  2. Orphans: files in sa_payment_proofs/ referenced by no row at all
 *     (superseded uploads, interrupted checkouts).
 *
 * Approved payments keep their proof forever — it's the audit trail
 * for money received.
 */
class PurgePaymentProofsCommand extends Command
{
    protected $signature = 'superadmin:purge-payment-proofs
                            {--days=90 : retention window for rejected-payment proofs}';

    protected $description = 'Delete orphaned and expired payment-proof files';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $deleted = 0;

        // 1. Rejected payments past retention — clear the column AND the
        //    file. Window keys on updated_at, not reviewed_at: superseded
        //        payments are rejected WITHOUT a review (NULL reviewed_at).
        SaPayment::where('status', SaPayment::STATUS_REJECTED)
            ->whereNotNull('proof_path')
            ->where('updated_at', '<', now()->subDays($days))
            ->select(['id', 'proof_path'])
            ->chunkById(200, function ($payments) use (&$deleted) {
                foreach ($payments as $payment) {
                    MySubscriptionController::deleteProofFile($payment->proof_path);
                    SaPayment::where('id', $payment->id)->update(['proof_path' => null]);
                    $deleted++;
                }
            });

        // 2. Orphaned files — anything on disk not referenced by a live row.
        $referenced = SaPayment::whereNotNull('proof_path')->pluck('proof_path')->flip();
        foreach (['local', 'public'] as $disk) {
            foreach (Storage::disk($disk)->allFiles('sa_payment_proofs') as $file) {
                if (! isset($referenced[$file])) {
                    Storage::disk($disk)->delete($file);
                    $deleted++;
                }
            }
        }

        $this->info(__('Purged :count payment-proof file(s).', ['count' => $deleted]));

        return self::SUCCESS;
    }
}
