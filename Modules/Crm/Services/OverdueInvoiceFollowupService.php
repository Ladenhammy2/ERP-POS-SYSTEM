<?php

namespace Modules\Crm\Services;

use App\Models\POSbot\Sale;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmFollowup;

/**
 * Generates urgent invoice follow-ups for overdue, unpaid sales.
 * Runs on schedule via crm:generate-overdue-followups — dedupes by
 * skipping sales that already have an open invoice_followup.
 */
class OverdueInvoiceFollowupService
{
    public function generate(?int $companyId = null): int
    {
        $query = Sale::withoutGlobalScopes()
            ->whereIn('payment_status', ['UNPAID', 'PARTIALLY_PAID'])
            ->whereNotNull('due_date')
            ->where('due_date', '<', now()->toDateString());

        if ($companyId) {
            $query->where('company_id', $companyId);
        }

        $created = 0;

        foreach ($query->get() as $sale) {
            $hasOpen = CrmFollowup::withoutGlobalScopes()
                ->where('sale_id', $sale->id)
                ->whereIn('status', ['scheduled', 'overdue'])
                ->exists();

            if ($hasOpen) {
                continue;
            }

            // Only create when the customer is a known CRM contact or the
            // sale's customer exists — fall back to a company-level note
            // follow-up attached to the sale's customer when possible.
            $contactId = CrmContact::withoutGlobalScopes()
                ->where('customer_id', $sale->customer_id)
                ->value('id');

            if (! $contactId) {
                continue; // No CRM contact — nothing to attach the task to.
            }

            CrmFollowup::create([
                'company_id' => $sale->company_id,
                'branch_id' => $sale->branch_id,
                'contact_id' => $contactId,
                'sale_id' => $sale->id,
                'title' => "Overdue invoice {$sale->invoice_no}",
                'description' => "Invoice {$sale->invoice_no} is past due "
                    ."({$sale->payment_status}, balance ".number_format((float) $sale->balance_due, 2)."). "
                    ."Follow up with the customer for payment.",
                'start_datetime' => now(),
                'end_datetime' => now()->addDay(),
                'status' => 'overdue',
                'type' => 'invoice_followup',
                'assigned_to' => $sale->sales_person_id ?? $sale->created_by,
                'created_by' => $sale->created_by,
            ]);

            $created++;
        }

        return $created;
    }
}
