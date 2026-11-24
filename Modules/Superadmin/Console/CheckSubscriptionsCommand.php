<?php

namespace Modules\Superadmin\Console;

use Illuminate\Console\Command;
use Modules\Superadmin\Jobs\SendEmail;
use Modules\Superadmin\Models\SaCompanyMeta;
use Modules\Superadmin\Services\SubscriptionService;

/**
 * Daily sweep — expire subscriptions past end+grace, and mail owners
 * renewal warnings at 7, 3 and 1 days before expiry.
 */
class CheckSubscriptionsCommand extends Command
{
    protected $signature = 'superadmin:check-subscriptions';
    protected $description = 'Expire overdue subscriptions and send renewal warnings';

    private const WARNINGS = [7 => 1, 3 => 2, 1 => 4]; // days → stage bit

    public function handle(SubscriptionService $service): int
    {
        // 1. Expire anything past its end + grace window
        $expired = $service->expireOverdue();
        foreach ($expired as $sub) {
            $this->notifyOwner($sub->company_id,
                __('Your subscription has expired'),
                __('Hi,')."\n\n"
                .__('Your :package subscription for ":company" has expired. Renew to keep making changes.', ['package' => $sub->package?->name, 'company' => $sub->company?->name]));
        }
        $this->info(__('Expired :count subscription(s).', ['count' => $expired->count()]));

        // 2. Renewal warnings — each stage mailed once per cycle
        foreach (self::WARNINGS as $days => $bit) {
            foreach ($service->expiringIn($days) as $sub) {
                if ($sub->expiry_notice_stage & $bit) {
                    continue;
                }
                $this->notifyOwner($sub->company_id,
                    __('Your subscription expires in :days day(s)', ['days' => $days]),
                    __('Hi,')."\n\n"
                    .__('Your :package subscription for ":company" expires in :days day(s). Renew now to avoid interruption.', ['package' => $sub->package?->name, 'company' => $sub->company?->name, 'days' => $days]));
                $sub->update(['expiry_notice_stage' => $sub->expiry_notice_stage | $bit]);
            }
        }

        return self::SUCCESS;
    }

    private function notifyOwner(int $companyId, string $subject, string $body): void
    {
        $email = SaCompanyMeta::where('company_id', $companyId)
            ->with('owner:id,email')->first()?->owner?->email;

        if ($email) {
            SendEmail::dispatch($email, $subject, $body);
        }
    }
}
