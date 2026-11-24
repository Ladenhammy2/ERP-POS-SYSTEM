<?php

namespace Modules\Crm\Console\Commands;

use Illuminate\Console\Command;
use Modules\Crm\Services\FollowupService;
use Modules\Crm\Services\OverdueInvoiceFollowupService;

class GenerateOverdueFollowupsCommand extends Command
{
    protected $signature = 'crm:generate-overdue-followups {--company= : Limit to a single company id}';

    protected $description = 'Mark elapsed follow-ups overdue and generate invoice follow-ups for unpaid sales past their due date.';

    public function handle(FollowupService $followups, OverdueInvoiceFollowupService $overdue): int
    {
        $flipped = $followups->markOverdue();
        $created = $overdue->generate($this->option('company') ? (int) $this->option('company') : null);

        $this->info(__('Marked :flipped follow-up(s) overdue; generated :created invoice follow-up(s).', ['flipped' => $flipped, 'created' => $created]));

        return self::SUCCESS;
    }
}
