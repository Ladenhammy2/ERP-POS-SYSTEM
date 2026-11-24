<?php

namespace Modules\Crm\Services;

use App\Models\POSbot\Customer;
use App\Models\POSbot\Supplier;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Models\CrmContact;

/**
 * Converts a CRM lead into operational entities — creates/links a POS
 * Customer (and/or Supplier), stamps conversion, and keeps the CRM
 * contact's follow-up/proposal history intact.
 */
class LeadConversionService
{
    /**
     * @throws \InvalidArgumentException when the contact is not a lead
     */
    public function convert(CrmContact $contact, ?int $existingCustomerId = null): CrmContact
    {
        if ($contact->type !== 'lead') {
            throw new \InvalidArgumentException(__('Only leads can be converted.'));
        }

        return DB::transaction(function () use ($contact, $existingCustomerId) {
            $customer = $existingCustomerId
                ? Customer::withoutGlobalScopes()
                    ->where('company_id', $contact->company_id)
                    ->findOrFail($existingCustomerId)
                : Customer::create($this->customerAttributes($contact));

            $contact->update([
                'type' => 'customer',
                'contact_status' => 'converted',
                'converted_at' => now(),
                'customer_id' => $customer->id,
            ]);

            return $contact->fresh();
        });
    }

    /**
     * Link the contact to a supplier record (for supplier/both types).
     */
    public function linkSupplier(CrmContact $contact): Supplier
    {
        return DB::transaction(function () use ($contact) {
            $supplier = Supplier::create([
                'company_id' => $contact->company_id,
                'branch_id' => $contact->branch_id,
                'name' => $contact->display_name,
                'contact_person' => trim(($contact->first_name ?? '').' '.($contact->last_name ?? '')) ?: null,
                'email' => $contact->email,
                'phone' => $contact->mobile,
                'alt_phone' => $contact->alternate_number,
                'tax_number' => $contact->tax_number,
                'address' => $contact->address_line_1,
                'city' => $contact->city,
                'state' => $contact->state,
                'postal_code' => $contact->zip_code,
                'country' => $contact->country,
                'is_active' => true,
            ]);

            $contact->update(['supplier_id' => $supplier->id]);

            return $supplier;
        });
    }

    private function customerAttributes(CrmContact $contact): array
    {
        return [
            'company_id' => $contact->company_id,
            'branch_id' => $contact->branch_id,
            'name' => $contact->display_name,
            'email' => $contact->email,
            'phone' => $contact->mobile,
            'alt_phone' => $contact->alternate_number,
            'tax_number' => $contact->tax_number,
            'address' => $contact->address_line_1,
            'city' => $contact->city,
            'state' => $contact->state,
            'postal_code' => $contact->zip_code,
            'country' => $contact->country,
            'is_active' => true,
        ];
    }
}
