<?php

namespace Modules\Crm\Console\Commands;

use Illuminate\Console\Command;
use Modules\Crm\Services\CampaignDispatchService;

class DispatchCampaignsCommand extends Command
{
    // scope-exempt: dispatch is per-row keyed — CampaignDispatchService pins each campaign/log by its own company_id.

    protected $signature = 'crm:dispatch-campaigns';

    protected $description = 'Send pending CRM campaign messages in batches (scheduled every 5 minutes).';

    public function handle(CampaignDispatchService $service): int
    {
        $attempted = $service->dispatchPending();

        $this->info(__('CRM campaign dispatch complete — :n message(s) attempted.', ['n' => $attempted]));

        return self::SUCCESS;
    }
}
