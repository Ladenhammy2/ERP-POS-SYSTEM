<?php

namespace Modules\Notifications\Console;

use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\Customer;
use App\Services\POSbot\CustomerLedgerService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Services\DispatchService;

/**
 * Monthly customer statement-of-account dispatch — replaces the old core
 * customers:send-statements command + SendCustomerStatementEmail job with
 * the templated 'statement_ledger' trigger, so the email subject/body,
 * channel toggles and delivery logging all live in the module.
 *
 * Scheduled monthlyOn(1, '08:00') by the module provider — vanishes with
 * the module folder.
 */
class CustomerStatementCommand extends Command
{
    protected $signature = 'notifications:customer-statements
                            {--month= : Period to cover, YYYY-MM (defaults to last month)}
                            {--company= : Restrict to a single company ID}
                            {--dry-run : List the customers who would be notified without sending}';

    protected $description = 'Send each active customer their monthly statement ledger via the statement_ledger notification template';

    public function handle(DispatchService $dispatch, CustomerLedgerService $ledger): int
    {
        if (! Schema::hasTable('ntf_templates') || ! Schema::hasTable('ntf_logs')) {
            return self::SUCCESS;
        }

        $month = $this->option('month');

        try {
            $from = $month
                ? Carbon::createFromFormat('Y-m', $month)->startOfMonth()
                : now()->subMonthNoOverflow()->startOfMonth();
        } catch (\Throwable) {
            $this->error(__('Invalid --month \':month\' — expected YYYY-MM.', ['month' => $month]));

            return self::FAILURE;
        }

        $to = $from->copy()->endOfMonth();
        $dryRun = (bool) $this->option('dry-run');

        $companies = Company::withoutGlobalScopes()->where('is_active', true)
            ->when($this->option('company'), fn ($q, $id) => $q->where('id', (int) $id))
            ->get();

        if ($companies->isEmpty()) {
            $this->info(__('No active companies found.'));

            return self::SUCCESS;
        }

        $this->info(__('Statement period: :from → :to', ['from' => $from->toDateString(), 'to' => $to->toDateString()]).($dryRun ? ' ' . __('(dry run)') : ''));

        $totalDispatched = 0;

        foreach ($companies as $company) {
            $template = NtfTemplate::forTrigger($company->id, 'statement_ledger');

            if (! $template || ! $template->is_active) {
                $this->line(__(':name: statement_ledger template inactive — skipped', ['name' => $company->name]));

                continue;
            }

            $customers = Customer::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('is_active', true)
                ->whereNotNull('email')
                ->where('email', '!=', '')
                ->get()
                ->filter(fn ($customer) => $ledger->hasActivity($customer, $from, $to));

            $this->info(__(':name: :count customer(s) with activity', ['name' => $company->name, 'count' => $customers->count()]));

            foreach ($customers as $customer) {
                $this->line('  ' . $customer->name . ' <' . $customer->email . '>');

                if (! $dryRun) {
                    $dispatch->trigger('statement_ledger', $customer, [
                        'statement_from' => $from->toDateString(),
                        'statement_to' => $to->toDateString(),
                    ]);
                }
            }

            if (! $dryRun && $customers->isNotEmpty()) {
                // audit_logs.user_id is NOT NULL — attribute the scheduled
                // run to the company's first admin, skip if none exists.
                $auditUserId = \App\Models\User::withoutGlobalScopes()
                    ->where('role', 'admin')
                    ->whereHas('companies', fn ($q) => $q->where('companies.id', $company->id))
                    ->value('id');

                if ($auditUserId) {
                    AuditLog::create([
                        'company_id' => $company->id,
                        'user_id' => $auditUserId,
                    'module' => 'customers',
                    'action' => 'sent',
                    'subject_type' => 'CustomerStatement',
                    'subject_id' => null,
                    'subject_name' => $from->format('M Y'),
                        'description' => "Dispatched {$customers->count()} customer statement notification(s) for {$from->format('M Y')}",
                        'ip_address' => null,
                        'user_agent' => null,
                    ]);
                }
            }

            $totalDispatched += $customers->count();
        }

        $this->info($dryRun
            ? __('Dry run complete — :count statement(s) would be sent.', ['count' => $totalDispatched])
            : __('Dispatched :count statement notification(s).', ['count' => $totalDispatched]));

        return self::SUCCESS;
    }
}
