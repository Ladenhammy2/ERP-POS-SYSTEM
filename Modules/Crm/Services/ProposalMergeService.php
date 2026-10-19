<?php

namespace Modules\Crm\Services;

use App\Models\Company;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmProposal;

/**
 * Renders proposal/template bodies by substituting merge tags with
 * contact, company, assignee and linked-proforma values.
 */
class ProposalMergeService
{
    /**
     * Canonical tag list surfaced in the UI (UltimatePOS-compatible names
     * plus the module's original aliases).
     */
    public const TAGS = [
        '{contact_name}', '{contact_company}', '{contact_email}', '{contact_mobile}',
        '{first_name}', '{last_name}', '{company_name}', '{email}', '{mobile}', '{address}',
        '{business_name}', '{current_date}', '{date}', '{assigned_user}',
        '{proposal_subject}', '{proposal_date}', '{quote_details}',
    ];

    public function render(string $body, CrmContact $contact, ?CrmProposal $proposal = null): string
    {
        return str_replace(
            array_keys($this->replacements($contact, $proposal)),
            array_values($this->replacements($contact, $proposal)),
            $body
        );
    }

    /**
     * Render merge tags in a subject line (no HTML table tags).
     */
    public function renderSubject(string $subject, CrmContact $contact, ?CrmProposal $proposal = null): string
    {
        $replacements = $this->replacements($contact, $proposal);
        unset($replacements['{quote_details}']);

        return str_replace(array_keys($replacements), array_values($replacements), $subject);
    }

    private function replacements(CrmContact $contact, ?CrmProposal $proposal): array
    {
        $contact->loadMissing('assignee:id,name');

        $companyName = $proposal?->company?->name
            ?? Company::query()->whereKey($proposal?->company_id ?? $contact->company_id)->value('name')
            ?? '';

        $contactName = e($contact->display_name);
        $company = e($contact->company_name ?? '');
        $email = e($contact->email ?? '');
        $mobile = e($contact->mobile ?? '');

        return [
            // UltimatePOS canonical names
            '{contact_name}' => $contactName,
            '{contact_company}' => $company,
            '{contact_email}' => $email,
            '{contact_mobile}' => $mobile,
            '{business_name}' => e($companyName),
            '{current_date}' => now()->toFormattedDateString(),
            '{assigned_user}' => e($contact->assignee?->name ?? ''),
            // Module aliases kept for backwards compatibility
            '{first_name}' => e($contact->first_name ?? ''),
            '{last_name}' => e($contact->last_name ?? ''),
            '{company_name}' => $company,
            '{email}' => $email,
            '{mobile}' => $mobile,
            '{address}' => e(trim(implode(', ', array_filter([
                $contact->address_line_1, $contact->city, $contact->state, $contact->country,
            ])))),
            '{date}' => now()->toFormattedDateString(),
            '{proposal_subject}' => e($proposal?->subject ?? ''),
            '{proposal_date}' => ($proposal?->created_at ?? now())->toFormattedDateString(),
            '{quote_details}' => $this->quoteDetails($proposal),
        ];
    }

    private function quoteDetails(?CrmProposal $proposal): string
    {
        $proforma = $proposal?->proforma;
        if (! $proforma) {
            return '';
        }

        $proforma->loadMissing('items.product:id,name,sku');

        $rows = $proforma->items->map(fn ($item) => sprintf(
            '<tr><td>%s</td><td style="text-align:right">%s</td><td style="text-align:right">%s</td><td style="text-align:right">%s</td></tr>',
            e($item->product->name ?? 'Item'),
            number_format((float) $item->quantity, 2),
            number_format((float) $item->unit_price, 2),
            number_format((float) $item->line_total, 2)
        ))->implode('');

        return '<table border="1" cellpadding="6" cellspacing="0" style="border-collapse:collapse;width:100%">'
            .'<thead><tr><th>Item</th><th style="text-align:right">Qty</th><th style="text-align:right">Unit Price</th><th style="text-align:right">Total</th></tr></thead>'
            ."<tbody>{$rows}</tbody>"
            .'<tfoot><tr><th colspan="3" style="text-align:right">Grand Total</th>'
            .'<th style="text-align:right">'.number_format((float) $proforma->grand_total, 2).'</th></tr></tfoot>'
            .'</table>';
    }
}
