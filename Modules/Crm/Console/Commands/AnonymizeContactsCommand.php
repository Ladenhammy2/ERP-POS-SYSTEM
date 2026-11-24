<?php

namespace Modules\Crm\Console\Commands;

use Illuminate\Console\Command;
use Modules\Crm\Services\ContactAnonymizationService;

class AnonymizeContactsCommand extends Command
{
    protected $signature = 'crm:anonymize-contacts {--company= : Limit the run to one company id}';

    protected $description = 'Anonymize inactive CRM contacts past their retention window (daily).';

    public function handle(ContactAnonymizationService $service): int
    {
        $results = $service->run($this->option('company') ? (int) $this->option('company') : null);

        foreach ($results as $companyId => $count) {
            $this->info(__('Company :cid: :n contact(s) anonymized.', ['cid' => $companyId, 'n' => $count]));
        }

        if ($results === []) {
            $this->info(__('No companies have a contact retention window configured.'));
        }

        return self::SUCCESS;
    }
}
