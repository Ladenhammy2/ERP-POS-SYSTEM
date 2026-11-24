<?php

namespace Modules\Superadmin\Console;

use App\Models\Company;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Daily sweep — remove accounts that never proved inbox ownership.
 *
 * Self-registered owners are created unverified and cannot sign in until
 * activation. A registration abandoned before activation leaves a fully
 * provisioned tenant (company + branch + seeded module rows) behind —
 * name squatting and storage bloat. After the grace window the user row
 * is deleted; a company left with ZERO members by that delete is the
 * dead self-registered tenant and is deleted too — every tenant table
 * cascades on companies (audit rows survive via SET NULL, so the
 * forensic trail persists). A never-verified user inside an otherwise
 * healthy company is removed without touching the tenant.
 */
class PurgeUnverifiedTenantsCommand extends Command
{
    protected $signature = 'superadmin:purge-unverified-tenants {--days=7 : Age an unverified account must reach before purging}';
    protected $description = 'Delete abandoned self-registered tenants and stale unverified accounts';

    public function handle(): int
    {
        $cutoff = now()->subDays((int) $this->option('days'));
        $purgedUsers = $purgedTenants = 0;

        // chunkById pages on `id > last` — deletions inside the loop
        // can't shift the window. withTrashed: an admin-deleted but
        // never-verified account still occupies the unique email index
        // and blocks re-registration — the sweep finishes it off.
        User::withTrashed()
            ->where('email_verification_required', true)
            ->whereNull('email_verified_at')
            ->where('created_at', '<', $cutoff)
            ->chunkById(100, function ($users) use (&$purgedUsers, &$purgedTenants) {
                foreach ($users as $user) {
                    // Memberships are collected BEFORE the delete —
                    // company_user cascades with the user row.
                    $companyIds = $user->companies()->pluck('companies.id');

                    DB::transaction(function () use ($user, $companyIds, &$purgedUsers, &$purgedTenants) {
                        // forceDelete, not delete — User is soft-deletable,
                        // and a soft-deleted row still occupies the unique
                        // email/username indexes, blocking re-registration.
                        $user->forceDelete();
                        $purgedUsers++;

                        foreach ($companyIds as $companyId) {
                            $company = Company::find($companyId);
                            if ($company && $company->users()->count() === 0) {
                                $company->delete();
                                $purgedTenants++;
                            }
                        }
                    });
                }
            });

        $this->info(__('Purged :users unverified user(s), :tenants abandoned tenant(s).', ['users' => $purgedUsers, 'tenants' => $purgedTenants]));

        return self::SUCCESS;
    }
}
