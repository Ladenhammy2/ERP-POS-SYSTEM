<?php

namespace Modules\LoyaltyPromotions\Console\Commands;

use Illuminate\Console\Command;
use Modules\LoyaltyPromotions\Services\LoyaltyService;

class ExpireLoyaltyPointsCommand extends Command
{
    protected $signature = 'loyalty:expire-points';
    protected $description = 'Sweep and expire unredeemed loyalty points past their expiry date';

    public function handle(LoyaltyService $service): int
    {
        $count = $service->expirePoints();
        $this->info(__('Expired :n points batches.', ['n' => $count]));
        return self::SUCCESS;
    }
}
