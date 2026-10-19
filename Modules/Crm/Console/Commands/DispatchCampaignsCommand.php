<?php

namespace Modules\Crm\Console\Commands;

use Illuminate\Console\Command;
use Modules\Crm\Services\CampaignDispatchService;

class DispatchCampaignsCommand extends Command
{
    protected $signature = 'crm:dispatch-campaigns';

    protected $description = 'Send pending CRM campaign messages in batches (scheduled every 5 minutes).';

    public function handle(CampaignDispatchService $service): int
    {
        $attempted = $service->dispatchPending();

        $this->info("CRM campaign dispatch complete — {$attempted} message(s) attempted.");

        return self::SUCCESS;
    }
}
