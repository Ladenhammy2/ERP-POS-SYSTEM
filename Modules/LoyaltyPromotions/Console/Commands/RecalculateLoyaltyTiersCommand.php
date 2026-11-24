<?php

namespace Modules\LoyaltyPromotions\Console\Commands;

use Illuminate\Console\Command;
use Modules\LoyaltyPromotions\Services\LoyaltyService;

class RecalculateLoyaltyTiersCommand extends Command
{
    protected $signature = 'loyalty:recalc-tiers';
    protected $description = 'Recalculate customer loyalty tiers based on rolling 12-month spend or lifetime points';

    public function handle(LoyaltyService $service): int
    {
        $count = $service->recalculateTiers();
        $this->info(__('Recalculated loyalty tiers for :n customer accounts.', ['n' => $count]));
        return self::SUCCESS;
    }
}
