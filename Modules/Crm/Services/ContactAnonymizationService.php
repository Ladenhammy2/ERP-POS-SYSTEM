<?php

namespace Modules\Crm\Services;

use App\Models\HRMbot\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Crm\Models\CrmCampaignLog;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmSetting;

/**
 * GDPR storage-limitation enforcement: contacts that have been inactive
 * longer than the company's retention window are anonymized — PII is
 * stripped, delivery/financial records survive, and a pii_hash is kept
 * so a re-registered person can still be deduplicated.
 *
 * Runs daily via crm:anonymize-contacts. Never touches converted
 * contacts (customer_id/supplier_id) — those are financial records.
 */
class ContactAnonymizationService
{
    private const BATCH_LIMIT = 500;

    /**
     * @return array<int, int> company_id => anonymized count
     */
    public function run(?int $companyId = null): array
    {
        $results = [];

        CrmSetting::withoutGlobalScopes()
            ->whereNotNull('contact_retention_days')
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->get()
            ->each(function (CrmSetting $settings) use (&$results) {
                $results[$settings->company_id] = $this->anonymizeForCompany($settings);
            });

        return $results;
    }

    private function anonymizeForCompany(CrmSetting $settings): int
    {
        $cutoff = now()->subDays((int) $settings->contact_retention_days);
        $count = 0;

        CrmContact::withoutGlobalScopes()
            ->where('company_id', $settings->company_id)
            ->where('contact_status', 'inactive')
            ->whereNull('anonymized_at')
            // Financial links are off-limits — erasure of a person, not
            // of the ledger.
            ->whereNull('customer_id')
            ->whereNull('supplier_id')
            ->where('updated_at', '<=', $cutoff)
            ->limit(self::BATCH_LIMIT)
            ->get()
            ->each(function (CrmContact $contact) use ($settings, &$count) {
                try {
                    DB::transaction(fn () => $this->anonymize($contact, $settings));
                    $count++;
                } catch (\Throwable $e) {
                    Log::warning('CRM contact anonymization failed', [
                        'contact' => $contact->id, 'error' => $e->getMessage(),
                    ]);
                }
            });

        return $count;
    }

    private function anonymize(CrmContact $contact, CrmSetting $settings): void
    {
        // One-way fingerprint of the erased identity — lets a future
        // contact create detect "this person existed before" without
        // storing the PII itself.
        $piiHash = hash('sha256', strtolower(implode('|', [
            trim((string) $contact->email),
            preg_replace('/\D+/', '', (string) $contact->mobile),
        ])));

        // Portal credentials die with the identity — the row stays for
        // the audit trail but can never authenticate again.
        if ($login = $contact->portalLogin()->withoutGlobalScopes()->first()) {
            $login->update([
                'username' => 'deleted_'.$login->id,
                // Random plaintext is hashed by the model cast — the
                // credential can never be authenticated again.
                'password' => \Illuminate\Support\Str::random(32),
                'is_active' => false,
            ]);
        }

        // Delivery evidence survives; the recipient's address does not.
        CrmCampaignLog::withoutGlobalScopes()
            ->where('contact_id', $contact->id)
            ->where('recipient_address', '!=', '[anonymized]')
            ->update(['recipient_address' => '[anonymized]']);

        $contact->update([
            'prefix' => null,
            'first_name' => 'Anonymized',
            'last_name' => null,
            'company_name' => "Anonymized #{$contact->id}",
            'email' => null,
            'mobile' => null,
            'alternate_number' => null,
            'tax_number' => null,
            'address_line_1' => null,
            'address_line_2' => null,
            'city' => null,
            'state' => null,
            'country' => null,
            'zip_code' => null,
            'custom_field1' => null,
            'custom_field2' => null,
            'custom_field3' => null,
            'custom_field4' => null,
            'marketing_opt_in' => false,
            'unsubscribed_at' => $contact->unsubscribed_at ?? now(),
            'anonymized_at' => now(),
            'pii_hash' => $piiHash,
        ]);

        AuditLog::create([
            'company_id' => $contact->company_id,
            'branch_id' => $contact->branch_id,
            'user_id' => null,
            'module' => 'crm_contact',
            'action' => 'anonymized',
            'subject_type' => 'CrmContact',
            'subject_id' => $contact->id,
            'subject_name' => "Contact #{$contact->id}",
            'description' => "CRM contact anonymized by retention policy ({$settings->contact_retention_days} days inactive)",
            'new_values' => ['retention_days' => $settings->contact_retention_days],
            'ip_address' => null,
            'user_agent' => 'crm:anonymize-contacts',
        ]);
    }
}
