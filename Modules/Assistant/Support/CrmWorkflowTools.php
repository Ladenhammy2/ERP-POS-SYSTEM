<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Modules\Crm\Models\CrmFollowup;

/**
 * CRM writes — the contact & follow-up workflow, replayed through the
 * real controllers so the duplicate guard, auto-assign rotation,
 * branch guard, recurrence materialization and audit trail all stay
 * authoritative.
 *
 * Every mutation previews first and takes a one-time confirm_token;
 * the preview records NOTHING. Contact deletes and lead conversion
 * stay a later phase (the contacts.delete grant is deliberately
 * separate from leads.manage).
 *
 * Args are plain English (phone, stage, starts) — the handlers
 * translate to the page's payload; output carries business labels
 * only (no *_id keys, enum codes, column or table names).
 */
trait CrmWorkflowTools
{
    private const CRM_WORKFLOW_TOOLS = [
        'create_crm_contact' => [
            'description' => 'CRM → Contacts: create a lead, customer, supplier or dual-type contact. The WHOLE form — type (required), first/last name OR company (at least one), prefix, email, phone + alternate, tax number, source, pipeline stage, assignee (leave empty for the auto-assign rotation), full address, four custom fields, marketing opt-in and location. The page duplicate guard runs on confirm: same email or phone anywhere in the company comes back as a warning, not a block — relay it. Previews first (confirm_token); creates nothing until confirmed. Requires crm.leads.manage.',
            'parameters' => [
                'type' => ['type' => 'string', 'required' => true, 'description' => 'lead | customer | supplier | both'],
                'first name' => ['type' => 'string', 'description' => 'Required unless company is given'],
                'last name' => ['type' => 'string', 'description' => 'Optional'],
                'company' => ['type' => 'string', 'description' => 'Company/organization name — required unless a first name is given'],
                'prefix' => ['type' => 'string', 'description' => 'Mr/Ms/Dr etc.'],
                'email' => ['type' => 'string', 'description' => 'Email address'],
                'phone' => ['type' => 'string', 'description' => 'Mobile / primary phone'],
                'alternate phone' => ['type' => 'string', 'description' => 'Second phone'],
                'tax number' => ['type' => 'string', 'description' => 'Tax / registration number'],
                'source' => ['type' => 'string', 'description' => 'Lead source name'],
                'stage' => ['type' => 'string', 'description' => 'Pipeline stage name'],
                'assignee' => ['type' => 'string', 'description' => 'Team member name — omit for auto-assign'],
                'address' => ['type' => 'string', 'description' => 'Address line 1'],
                'address line 2' => ['type' => 'string', 'description' => 'Address line 2'],
                'city' => ['type' => 'string', 'description' => 'City'],
                'state' => ['type' => 'string', 'description' => 'State/region'],
                'country' => ['type' => 'string', 'description' => 'Country'],
                'zip' => ['type' => 'string', 'description' => 'Postal code'],
                'opt-in' => ['type' => 'boolean', 'description' => 'Marketing opt-in — may receive campaigns (default true)'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" for company-level'],
                'custom field 1' => ['type' => 'string'], 'custom field 2' => ['type' => 'string'],
                'custom field 3' => ['type' => 'string'], 'custom field 4' => ['type' => 'string'],
            ],
            'permission' => 'crm.leads.manage', 'module' => 'Crm', 'handler' => 't_create_crm_contact',
        ],
        'update_crm_contact' => [
            'description' => 'CRM → Contacts: edit any field of an existing contact — merges changes; fields not given stay as they are. Same field names as create_crm_contact, plus status (active/inactive/converted) and unsubscribed (true honors an opt-out immediately — they stop receiving campaigns). Previews the diff first (confirm_token). Requires crm.leads.manage.',
            'parameters' => [
                'contact' => ['type' => 'string', 'required' => true, 'description' => 'Name, company, email or phone of the contact'],
                'type' => ['type' => 'string', 'description' => 'lead | customer | supplier | both'],
                'status' => ['type' => 'string', 'description' => 'active | inactive | converted'],
                'first name' => ['type' => 'string'], 'last name' => ['type' => 'string'],
                'company' => ['type' => 'string'], 'prefix' => ['type' => 'string'],
                'email' => ['type' => 'string'], 'phone' => ['type' => 'string'],
                'alternate phone' => ['type' => 'string'], 'tax number' => ['type' => 'string'],
                'source' => ['type' => 'string'], 'stage' => ['type' => 'string'],
                'assignee' => ['type' => 'string'],
                'address' => ['type' => 'string'], 'address line 2' => ['type' => 'string'],
                'city' => ['type' => 'string'], 'state' => ['type' => 'string'],
                'country' => ['type' => 'string'], 'zip' => ['type' => 'string'],
                'opt-in' => ['type' => 'boolean', 'description' => 'Marketing opt-in'],
                'unsubscribed' => ['type' => 'boolean', 'description' => 'true = honor an opt-out request now'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" for company-level'],
                'custom field 1' => ['type' => 'string'], 'custom field 2' => ['type' => 'string'],
                'custom field 3' => ['type' => 'string'], 'custom field 4' => ['type' => 'string'],
            ],
            'permission' => 'crm.leads.manage', 'module' => 'Crm', 'handler' => 't_update_crm_contact',
        ],
        'assign_crm_contact' => [
            'description' => 'CRM → Contacts: re-home a contact to a different team member. Give the contact (name/company/email/phone) and the new assignee (team member name). Audited. Previews first (confirm_token). Requires crm.leads.manage.',
            'parameters' => [
                'contact' => ['type' => 'string', 'required' => true, 'description' => 'Name, company, email or phone'],
                'assignee' => ['type' => 'string', 'required' => true, 'description' => 'Team member name'],
            ],
            'permission' => 'crm.leads.manage', 'module' => 'Crm', 'handler' => 't_assign_crm_contact',
        ],
        'convert_crm_contact' => [
            'description' => 'CRM → Contacts: convert a lead into a real customer — a customer record is created in the customer list (name, contact details and address copied over) and the contact is marked converted. Optionally link an existing customer instead of creating one. Only leads convert — customers/suppliers refuse. Audited. Previews first (confirm_token). Requires crm.leads.manage.',
            'parameters' => [
                'contact' => ['type' => 'string', 'required' => true, 'description' => 'Lead name, company, email or phone'],
                'customer' => ['type' => 'string', 'description' => 'Existing customer name/code to LINK instead of creating one'],
            ],
            'permission' => 'crm.leads.manage', 'module' => 'Crm', 'handler' => 't_convert_crm_contact',
        ],
        'delete_crm_contact' => [
            'description' => 'CRM → Contacts: permanently delete a contact — needs a written reason (min 5 chars) and the dedicated delete grant. Contacts with history (follow-ups, proposals, campaign records, a linked customer/supplier) can NOT be deleted — the page says set them inactive instead; the preview tells you what is blocking. PII is destroyed and cannot be undone. Audited with the reason. Previews first (confirm_token). Requires crm.contacts.delete.',
            'parameters' => [
                'contact' => ['type' => 'string', 'required' => true, 'description' => 'Contact name, company, email or phone'],
                'reason' => ['type' => 'string', 'required' => true, 'description' => 'Why it is being deleted (min 5 chars) — goes to the audit trail'],
            ],
            'permission' => 'crm.contacts.delete', 'module' => 'Crm', 'handler' => 't_delete_crm_contact',
        ],
        'create_crm_followup' => [
            'description' => 'CRM → Follow-ups: schedule a call, meeting or invoice chase for a contact. Fields: contact (required — name/company), title (required), description, starts (required date-time like "2026-04-10 14:00"), optional ends, type lead/customer/invoice follow-up, category, linked invoice number for invoice chases, assignee (defaults to you), location, and recurrence (recurring=true, every=N, unit days|weeks|months — the page materializes the future occurrences). Previews first (confirm_token). Requires crm.followups.manage.',
            'parameters' => [
                'contact' => ['type' => 'string', 'required' => true, 'description' => 'Contact name or company'],
                'title' => ['type' => 'string', 'required' => true, 'description' => 'What the follow-up is'],
                'description' => ['type' => 'string', 'description' => 'Notes'],
                'starts' => ['type' => 'string', 'required' => true, 'description' => 'Start date-time "Y-m-d H:i" or date'],
                'ends' => ['type' => 'string', 'description' => 'End date-time — must be at/after start'],
                'type' => ['type' => 'string', 'required' => true, 'description' => 'lead | customer | invoice'],
                'category' => ['type' => 'string', 'description' => 'Follow-up category name'],
                'invoice' => ['type' => 'string', 'description' => 'Linked invoice number (for invoice chases)'],
                'assignee' => ['type' => 'string', 'description' => 'Team member name — defaults to you'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" for company-level'],
                'recurring' => ['type' => 'boolean', 'description' => 'Schedule future occurrences too'],
                'every' => ['type' => 'integer', 'description' => 'Recurrence interval 1–365 (with unit)'],
                'unit' => ['type' => 'string', 'description' => 'days | weeks | months'],
            ],
            'permission' => 'crm.followups.manage', 'module' => 'Crm', 'handler' => 't_create_crm_followup',
        ],
        'update_crm_followup' => [
            'description' => 'CRM → Follow-ups: edit a scheduled activity — retitle, reschedule, recategorize, retype, relink the contact/invoice or reassign. Merges changes; unset fields stay. Find the follow-up by its title or the contact name. Previews the diff first (confirm_token). Requires crm.followups.manage.',
            'parameters' => [
                'followup' => ['type' => 'string', 'required' => true, 'description' => 'Follow-up title or contact name'],
                'title' => ['type' => 'string'], 'description' => ['type' => 'string'],
                'starts' => ['type' => 'string', 'description' => 'New start date-time'],
                'ends' => ['type' => 'string', 'description' => 'New end date-time'],
                'type' => ['type' => 'string', 'description' => 'lead | customer | invoice'],
                'category' => ['type' => 'string'], 'contact' => ['type' => 'string'],
                'invoice' => ['type' => 'string', 'description' => 'Linked invoice number'],
                'assignee' => ['type' => 'string'],
                'status' => ['type' => 'string', 'description' => 'scheduled | completed | cancelled | overdue — or use update_crm_followup_status'],
            ],
            'permission' => 'crm.followups.manage', 'module' => 'Crm', 'handler' => 't_update_crm_followup',
        ],
        'update_crm_followup_status' => [
            'description' => 'CRM → Follow-ups: mark a follow-up completed (the daily "done it" action) or cancelled — also scheduled/overdue for resets. Find it by title or contact name. Audited. Previews first (confirm_token). Requires crm.followups.manage.',
            'parameters' => [
                'followup' => ['type' => 'string', 'required' => true, 'description' => 'Follow-up title or contact name'],
                'status' => ['type' => 'string', 'required' => true, 'description' => 'completed | cancelled | scheduled | overdue'],
            ],
            'permission' => 'crm.followups.manage', 'module' => 'Crm', 'handler' => 't_update_crm_followup_status',
        ],
        'delete_crm_followup' => [
            'description' => 'CRM → Follow-ups: delete a scheduled activity permanently (the audit trail keeps who/when). Prefer marking it cancelled when the contact may need the history. Find it by title or contact name. Previews first (confirm_token). Requires crm.followups.manage.',
            'parameters' => [
                'followup' => ['type' => 'string', 'required' => true, 'description' => 'Follow-up title or contact name'],
            ],
            'permission' => 'crm.followups.manage', 'module' => 'Crm', 'handler' => 't_delete_crm_followup',
        ],
    ];

    // =====================================================================
    // Contact writes
    // =====================================================================

    private function t_create_crm_contact(array $a, $user): array
    {
        [$params, $notes, $err] = $this->crmContactParams($a, creating: true);
        if ($err) {
            return $err;
        }
        $target = md5(json_encode(\Illuminate\Support\Arr::except($params, ['client_request_id'])));

        if (! self::confirmTokenValid($a, 'create_crm_contact', $target, $user)) {
            $replay = \Illuminate\Support\Arr::except($a, ['confirm_token'])
                + ['client_request_id' => $params['client_request_id']];
            $dupes = $this->crmFindDuplicates($params);
            return $this->crmPreview($user, 'create_crm_contact', $target, $replay, function () use ($params, $notes, $dupes) {
                $who = trim(($params['first_name'] ?? '') . ' ' . ($params['last_name'] ?? '')) ?: ($params['company_name'] ?? '?');
                $bits = "About to create a {$this->crmContactTypeLabel($params['type'])} contact '{$who}'"
                    . (! empty($params['company_name']) && trim(($params['first_name'] ?? '') . ($params['last_name'] ?? '')) ? " ({$params['company_name']})" : '')
                    . ' — ' . ($notes ? implode(', ', $notes) : 'basic details only')
                    . ($dupes !== '' ? ". {$dupes}" : '')
                    . '.';
                return $bits;
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ContactController::class)
            ->store(Request::create('/crm/api/contacts', 'POST', $params), app(\Modules\Crm\Services\AutoAssignService::class)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $c = $body['data'];
        $dupes = collect($body['duplicates'] ?? [])->map(function ($d) {
            $name = $d['name'] ?? 'a contact outside your visibility';
            $parts = array_filter([$d['email'] ?? null, $d['mobile'] ?? null]);
            return $name . ($parts ? ' (' . implode(', ', $parts) . ')' : '');
        })->values()->all();

        return [
            'summary' => "Created {$this->crmContactTypeLabel($c['type'])} contact {$this->crmContactName($c)}"
                . (! empty($c['assignee']['name']) ? " — assigned to {$c['assignee']['name']}" : '')
                . (! empty($c['source']['name']) ? ", source {$c['source']['name']}" : '')
                . (! empty($c['life_stage']['name']) ? ", stage {$c['life_stage']['name']}" : '') . '.'
                . ($dupes ? ' Possible duplicates found: ' . implode('; ', $dupes) . ' — review them on the contact page if unintended.' : ''),
            'data' => [
                'name' => $this->crmContactName($c),
                'type' => $this->crmContactTypeLabel($c['type']),
                'assigned to' => $c['assignee']['name'] ?? 'unassigned',
                'source' => $c['source']['name'] ?? '—',
                'stage' => $c['life_stage']['name'] ?? '—',
                'possible duplicates' => $dupes ?: 'none',
            ],
        ];
    }

    private function t_update_crm_contact(array $a, $user): array
    {
        $contact = $this->crmContactResolve(trim((string) ($a['contact'] ?? '')));
        if (is_array($contact)) {
            return $contact;
        }
        [$params, $notes, $err] = $this->crmContactParams($a, creating: false);
        if ($err) {
            return $err;
        }
        if (empty($params)) {
            return ['summary' => 'Nothing to change — give me at least one field to update.'];
        }
        $target = "{$contact->id}:" . md5(json_encode($params));

        if (! self::confirmTokenValid($a, 'update_crm_contact', $target, $user)) {
            $replay = \Illuminate\Support\Arr::except($a, ['confirm_token']);
            $diffs = $this->crmContactDiffs($contact, $params);
            return $this->crmPreview($user, 'update_crm_contact', $target, $replay, function () use ($contact, $diffs) {
                return "About to update {$this->crmContactName($contact->toArray())}: " . implode('; ', $diffs) . '.';
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ContactController::class)
            ->update(Request::create("/crm/api/contacts/{$contact->id}", 'PUT', $params), $contact->fresh()));
        if (is_array($res)) {
            return $res;
        }
        $c = $res->getData(true)['data'];
        return [
            'summary' => "Updated {$this->crmContactName($c)} — {$this->crmContactTypeLabel($c['type'])}, "
                . ($c['contact_status'] ?? 'active') . ', assigned to ' . ($c['assignee']['name'] ?? 'unassigned') . '.',
            'data' => [
                'name' => $this->crmContactName($c),
                'type' => $this->crmContactTypeLabel($c['type']),
                'status' => $this->posLabel($c['contact_status'] ?? ''),
                'assigned to' => $c['assignee']['name'] ?? 'unassigned',
                'source' => $c['source']['name'] ?? '—',
                'stage' => $c['life_stage']['name'] ?? '—',
            ],
        ];
    }

    private function t_assign_crm_contact(array $a, $user): array
    {
        $contact = $this->crmContactResolve(trim((string) ($a['contact'] ?? '')));
        if (is_array($contact)) {
            return $contact;
        }
        $ref = trim((string) ($a['assignee'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Who should own it? Give me a team member name.'];
        }
        $assignee = $this->crmUserResolve($ref);
        if (is_array($assignee)) {
            return $assignee;
        }
        $assigneeName = \App\Models\User::find($assignee)?->name ?? $ref;
        $target = "{$contact->id}:{$assignee}";

        if (! self::confirmTokenValid($a, 'assign_crm_contact', $target, $user)) {
            return $this->crmPreview($user, 'assign_crm_contact', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => "About to assign {$this->crmContactName($contact->toArray())} to {$assigneeName}"
                    . ($contact->assignee ? " (currently {$contact->assignee->name})" : ' (currently unassigned)') . '.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ContactController::class)
            ->assign(Request::create("/crm/api/contacts/{$contact->id}/assign", 'POST', ['assigned_to' => $assignee]), $contact->fresh()));
        if (is_array($res)) {
            return $res;
        }
        $c = $res->getData(true)['data'];
        return [
            'summary' => "Assigned {$this->crmContactName($c)} to " . ($c['assignee']['name'] ?? $ref) . '.',
            'data' => ['contact' => $this->crmContactName($c), 'assigned to' => $c['assignee']['name'] ?? '—'],
        ];
    }

    private function t_convert_crm_contact(array $a, $user): array
    {
        $contact = $this->crmContactResolve(trim((string) ($a['contact'] ?? '')));
        if (is_array($contact)) {
            return $contact;
        }
        if ($contact->type !== 'lead') {
            return ['summary' => "{$this->crmContactName($contact->toArray())} is a {$this->crmContactTypeLabel($contact->type)} — only leads can be converted."];
        }

        $customerId = null;
        $customerLabel = '';
        $ref = trim((string) ($a['customer'] ?? ''));
        if ($ref !== '') {
            $cust = $this->resolveCustomer($ref);
            if ($cust instanceof \App\Models\POSbot\Customer) {
                $customerId = $cust->id;
                $customerLabel = " — linking the existing customer '{$cust->name}" . ($cust->code ? " ({$cust->code})" : '') . "'";
            } elseif ($cust instanceof \Illuminate\Support\Collection) {
                return ['summary' => "Several customers match '{$ref}': "
                    . $cust->map(fn ($c) => $c->name . ($c->code ? " ({$c->code})" : ''))->implode(', ') . ' — which one?'];
            } else {
                return ['summary' => "No active customer matching '{$ref}' — leave 'customer' empty to create a fresh record."];
            }
        }
        $target = "conv:{$contact->id}:{$customerId}";

        if (! self::confirmTokenValid($a, 'convert_crm_contact', $target, $user)) {
            return $this->crmPreview($user, 'convert_crm_contact', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => "About to convert lead {$this->crmContactName($contact->toArray())}"
                    . ($customerId ? $customerLabel : ' — a REAL customer record will be created in the customer list (name, contact details and address copied over)')
                    . ' and the contact will be marked converted.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ContactController::class)
            ->convert(
                Request::create("/crm/api/contacts/{$contact->id}/convert", 'POST', $customerId ? ['customer_id' => $customerId] : []),
                $contact->fresh(),
                app(\Modules\Crm\Services\LeadConversionService::class)
            ));
        if (is_array($res)) {
            return $res;
        }
        $c = $res->getData(true)['data'];
        $cust = $c['customer'] ?? null;
        return [
            'summary' => "Converted {$this->crmContactName($c)} — "
                . ($cust ? "customer record '{$cust['name']}" . (! empty($cust['code']) ? " ({$cust['code']})" : '') . "' now exists in the customer list" : 'the lead is now a customer')
                . '. Follow-ups and proposals stay on the contact.',
            'data' => [
                'contact' => $this->crmContactName($c),
                'type' => $this->crmContactTypeLabel($c['type'] ?? 'customer'),
                'status' => $this->posLabel($c['contact_status'] ?? 'converted'),
                'customer record' => $cust ? $cust['name'] . (! empty($cust['code']) ? " ({$cust['code']})" : '') : '—',
            ],
        ];
    }

    private function t_delete_crm_contact(array $a, $user): array
    {
        // The route gates on crm.leads.manage and the method on
        // crm.contacts.delete — replay bypasses the router, so mirror both.
        if (! $user->hasPermission('crm.leads.manage')) {
            return ['summary' => 'Not permitted — deleting contacts needs the leads-management grant on top of the delete grant.'];
        }
        $contact = $this->crmContactResolve(trim((string) ($a['contact'] ?? '')));
        if (is_array($contact)) {
            return $contact;
        }
        $reason = trim((string) ($a['reason'] ?? ''));
        if (mb_strlen($reason) < 5) {
            return ['summary' => 'A reason is required — at least 5 characters. It is written to the audit trail (e.g. "duplicate entry" or "requested removal").'];
        }
        // Mirror the page's history guard — a doomed confirm is a bad UX,
        // so refuse BEFORE minting a token.
        if ($blocked = $this->crmContactHistory($contact)) {
            return ['summary' => "{$this->crmContactName($contact->toArray())} cannot be deleted — {$blocked}. Set it inactive instead (update_crm_contact with status: inactive), or ask about anonymization."];
        }
        $target = "del:{$contact->id}:" . md5($reason);

        if (! self::confirmTokenValid($a, 'delete_crm_contact', $target, $user)) {
            return $this->crmPreview($user, 'delete_crm_contact', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => "About to permanently delete {$this->crmContactName($contact->toArray())} — personal details are destroyed and cannot be undone (reason recorded: \"{$reason}\").");
        }

        $req = Request::create("/crm/api/contacts/{$contact->id}", 'DELETE', ['reason' => $reason]);
        // destroy() checks $request->user() (not the Auth facade) for the
        // delete grant — a bare Request::create carries no resolver.
        $req->setUserResolver(fn () => $user);
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ContactController::class)
            ->destroy($req, $contact->fresh()));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$this->crmContactName($contact->toArray())} deleted — the reason is on the audit trail."];
    }

    /** Mirror of the destroy endpoint's history guard — returns the blocker list or null. */
    private function crmContactHistory($contact): ?string
    {
        $history = collect([
            'follow-ups' => $contact->followups()->exists(),
            'proposals' => $contact->proposals()->exists(),
            'campaign records' => \Modules\Crm\Models\CrmCampaignLog::withoutGlobalScopes()
                ->where('contact_id', $contact->id)->exists(),
            'a linked customer' => (bool) $contact->customer_id,
            'a linked supplier' => (bool) $contact->supplier_id,
        ])->filter()->keys();

        return $history->isNotEmpty() ? 'it has ' . $history->implode(', ') : null;
    }

    // =====================================================================
    // Follow-up writes
    // =====================================================================

    private function t_create_crm_followup(array $a, $user): array
    {
        [$params, $err] = $this->crmFollowupParams($a, creating: true);
        if (is_array($err)) {
            return $err;
        }
        $target = md5(json_encode(\Illuminate\Support\Arr::except($params, ['client_request_id', '_assignee_label'])));

        if (! self::confirmTokenValid($a, 'create_crm_followup', $target, $user)) {
            $replay = \Illuminate\Support\Arr::except($a, ['confirm_token'])
                + ['client_request_id' => $params['client_request_id']];
            return $this->crmPreview($user, 'create_crm_followup', $target, $replay, function () use ($params, $a) {
                $recur = ! empty($params['is_recurring'])
                    ? ' — recurring every ' . (int) $params['recurrence_interval'] . ' ' . $params['recurrence_type'] . ' (the page schedules the future occurrences)'
                    : '';
                return "About to schedule {$this->crmFollowupTypeLabel($params['type'])} '{$params['title']}' for {$a['contact']}"
                    . ' on ' . substr((string) $params['start_datetime'], 0, 16)
                    . (! empty($params['end_datetime']) ? ' → ' . substr((string) $params['end_datetime'], 0, 16) : '')
                    . (! empty($params['sale_id']) ? ', chasing an invoice' : '')
                    . ($params['_assignee_label'] ?? '') . $recur . '.';
            });
        }
        unset($params['_assignee_label']);

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\FollowupController::class)
            ->store(Request::create('/crm/api/followups', 'POST', $params), app(\Modules\Crm\Services\FollowupService::class)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $f = $body['data'];
        $count = (int) ($body['occurrences'] ?? 1);
        return [
            'summary' => ($body['message'] ?? 'Follow-up created.')
                . ($count > 1 ? " The recurrence materialized {$count} occurrences." : ''),
            'data' => $this->crmFollowupRow($f),
        ];
    }

    private function t_update_crm_followup(array $a, $user): array
    {
        $followup = $this->crmFollowupResolve(trim((string) ($a['followup'] ?? '')));
        if (is_array($followup)) {
            return $followup;
        }
        [$params, $err] = $this->crmFollowupParams($a, creating: false);
        if (is_array($err)) {
            return $err;
        }
        if (empty($params)) {
            return ['summary' => 'Nothing to change — give me at least one field to update.'];
        }
        $target = "{$followup->id}:" . md5(json_encode($params));

        if (! self::confirmTokenValid($a, 'update_crm_followup', $target, $user)) {
            $replay = \Illuminate\Support\Arr::except($a, ['confirm_token']);
            $diffs = $this->crmFollowupDiffs($followup, $params);
            return $this->crmPreview($user, 'update_crm_followup', $target, $replay,
                fn () => "About to update follow-up '{$followup->title}': " . implode('; ', $diffs) . '.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\FollowupController::class)
            ->update(Request::create("/crm/api/followups/{$followup->id}", 'PUT', $params), $followup->fresh()));
        if (is_array($res)) {
            return $res;
        }
        $f = $res->getData(true)['data'];
        return [
            'summary' => "Updated follow-up '{$f['title']}' — {$this->posLabel($f['status'] ?? '')}, "
                . substr((string) $f['start_datetime'], 0, 16)
                . (! empty($f['assignee']['name']) ? ", assigned to {$f['assignee']['name']}" : '') . '.',
            'data' => $this->crmFollowupRow($f),
        ];
    }

    private function t_update_crm_followup_status(array $a, $user): array
    {
        $followup = $this->crmFollowupResolve(trim((string) ($a['followup'] ?? '')));
        if (is_array($followup)) {
            return $followup;
        }
        $status = $this->crmStatus($a['status'] ?? null, ['scheduled', 'completed', 'cancelled', 'overdue']);
        if ($status === null) {
            return ['summary' => "Unknown status '{$a['status']}' — use completed, cancelled, scheduled or overdue."];
        }
        $target = "{$followup->id}:{$status}";

        if (! self::confirmTokenValid($a, 'update_crm_followup_status', $target, $user)) {
            return $this->crmPreview($user, 'update_crm_followup_status', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => "About to mark follow-up '{$followup->title}' as {$status}"
                    . ($followup->status !== 'scheduled' ? " (currently {$this->posLabel($followup->status)})" : '') . '.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\FollowupController::class)
            ->updateStatus(Request::create("/crm/api/followups/{$followup->id}/status", 'PUT', ['status' => $status]), $followup->fresh()));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Follow-up '{$followup->title}' marked {$status}."];
    }

    private function t_delete_crm_followup(array $a, $user): array
    {
        $followup = $this->crmFollowupResolve(trim((string) ($a['followup'] ?? '')));
        if (is_array($followup)) {
            return $followup;
        }
        $target = "del:{$followup->id}";

        if (! self::confirmTokenValid($a, 'delete_crm_followup', $target, $user)) {
            return $this->crmPreview($user, 'delete_crm_followup', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => "About to delete follow-up '{$followup->title}'"
                    . (! empty($followup->contact) ? ' for ' . $this->crmContactName($followup->contact->toArray()) : '')
                    . ' permanently — marking it cancelled keeps the history if you would rather do that.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\FollowupController::class)
            ->destroy($followup->fresh()));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Follow-up '{$followup->title}' deleted."];
    }

    // =====================================================================
    // Payload building — English args → the page's request shape
    // =====================================================================

    /** Contact create/update params. Returns [params, humanNotes, error?] */
    private function crmContactParams(array $a, bool $creating): array
    {
        $params = [];
        $notes = [];

        $type = $this->crmContactType($a['type'] ?? null);
        if ($type === null && trim((string) ($a['type'] ?? '')) !== '') {
            return [null, null, ['summary' => "Unknown contact type '{$a['type']}' — use lead, customer, supplier or both."]];
        }
        if ($creating && $type === null) {
            return [null, null, ['summary' => 'Contact type is required — lead, customer, supplier or both.']];
        }
        if ($type !== null) {
            $params['type'] = $type;
        }

        if (! $creating || ! empty($a['status'])) {
            $st = $this->crmStatus($a['status'] ?? null, ['active', 'inactive', 'converted']);
            if ($st !== null) {
                $params['contact_status'] = $st;
            } elseif (trim((string) ($a['status'] ?? '')) !== '') {
                return [null, null, ['summary' => "Unknown contact status '{$a['status']}' — use active, inactive or converted."]];
            }
        }

        $first = trim((string) ($a['first name'] ?? $a['first_name'] ?? ''));
        $last = trim((string) ($a['last name'] ?? $a['last_name'] ?? ''));
        $company = trim((string) ($a['company'] ?? $a['company_name'] ?? ''));
        if ($creating && $first === '' && $company === '') {
            return [null, null, ['summary' => 'Give me at least a first name or a company name.']];
        }
        foreach ([
            ['first name', 'first_name', $first !== '' ? $first : ($a['first_name'] ?? null)],
            ['last name', 'last_name', $last !== '' ? $last : ($a['last_name'] ?? null)],
            ['company', 'company_name', $company !== '' ? $company : ($a['company_name'] ?? null)],
            ['prefix', 'prefix', null], ['email', 'email', null],
            ['phone', 'mobile', $a['phone'] ?? $a['mobile'] ?? null],
            ['alternate phone', 'alternate_number', $a['alternate phone'] ?? $a['alternate_number'] ?? null],
            ['tax number', 'tax_number', $a['tax number'] ?? $a['tax_number'] ?? null],
            ['address', 'address_line_1', $a['address'] ?? $a['address_line_1'] ?? null],
            ['address line 2', 'address_line_2', $a['address line 2'] ?? null],
            ['city', 'city', null], ['state', 'state', null], ['country', 'country', null],
            ['zip', 'zip_code', $a['zip'] ?? $a['zip_code'] ?? null],
            ['custom field 1', 'custom_field1', null], ['custom field 2', 'custom_field2', null],
            ['custom field 3', 'custom_field3', null], ['custom field 4', 'custom_field4', null],
        ] as [$arg, $key, $mapped]) {
            $v = $mapped !== null ? $mapped : ($a[$arg] ?? null);
            if ($v === null) {
                continue;
            }
            $v = trim((string) $v);
            if ($v === '') {
                continue;
            }
            $params[$key] = $v;
        }

        // Resolvable references — names to ids.
        foreach ([['source', 'crmSourceResolve', 'source_id', 'lead source'], ['stage', 'crmStageResolve', 'life_stage_id', 'pipeline stage']] as [$arg, $fn, $key, $label]) {
            $ref = trim((string) ($a[$arg] ?? ''));
            if ($ref === '') {
                continue;
            }
            $id = $this->{$fn}($ref);
            if (is_array($id)) {
                return [null, null, $id];
            }
            $params[$key] = $id;
            $notes[] = "{$label}: {$ref}";
        }
        $ref = trim((string) ($a['assignee'] ?? $a['assigned'] ?? ''));
        if ($ref !== '') {
            $id = $this->crmUserResolve($ref);
            if (is_array($id)) {
                return [null, null, $id];
            }
            $params['assigned_to'] = $id;
            $notes[] = "assigned to {$ref}";
        } elseif ($creating) {
            $notes[] = 'auto-assigned by the company rotation';
        }

        if (array_key_exists('opt-in', $a) || array_key_exists('opt_in', $a) || array_key_exists('marketing_opt_in', $a)) {
            $opt = $a['opt-in'] ?? $a['opt_in'] ?? $a['marketing_opt_in'];
            $params['marketing_opt_in'] = filter_var($opt, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $opt;
        }
        if (! $creating && array_key_exists('unsubscribed', $a)) {
            $params['unsubscribed'] = filter_var($a['unsubscribed'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $a['unsubscribed'];
            if ($params['unsubscribed']) {
                $notes[] = 'honoring an opt-out — campaigns stop';
            }
        }

        $ref = trim((string) ($a['location'] ?? ''));
        if ($ref !== '') {
            $loc = $this->resolveTransferLocation($ref);
            if (is_array($loc)) {
                return [null, null, ['summary' => str_replace('{side}', 'location', $loc['summary'])]];
            }
            $params['branch_id'] = $loc === 0 ? null : $loc; // explicit null = head office per BranchGuard
            $notes[] = $loc === 0 ? 'company-level (head office)' : "location {$ref}";
        }

        if ($creating) {
            $params['client_request_id'] = trim((string) ($a['client_request_id'] ?? '')) ?: 'assist-crm-' . \Illuminate\Support\Str::uuid();
        }
        return [$params, $notes, null];
    }

    /** Follow-up create/update params. Returns [params, error?] */
    private function crmFollowupParams(array $a, bool $creating): array
    {
        $params = [];

        $ref = trim((string) ($a['contact'] ?? ''));
        if ($creating && $ref === '') {
            return [null, ['summary' => 'Which contact is this for?']];
        }
        if ($ref !== '') {
            $c = $this->crmContactResolve($ref);
            if (is_array($c)) {
                return [null, $c];
            }
            $params['contact_id'] = $c->id;
        }

        foreach ([['title', 'title'], ['description', 'description']] as [$arg, $key]) {
            if (isset($a[$arg]) && trim((string) $a[$arg]) !== '') {
                $params[$key] = trim((string) $a[$arg]);
            }
        }
        if ($creating && empty($params['title'])) {
            return [null, ['summary' => 'The follow-up needs a title — what is the activity?']];
        }

        $starts = trim((string) ($a['starts'] ?? $a['start'] ?? $a['start_datetime'] ?? ''));
        if ($creating && $starts === '') {
            return [null, ['summary' => 'When does it start? Give me a date or date-time.']];
        }
        if ($starts !== '') {
            $params['start_datetime'] = $starts;
        }
        $ends = trim((string) ($a['ends'] ?? $a['end'] ?? $a['end_datetime'] ?? ''));
        if ($ends !== '') {
            $params['end_datetime'] = $ends;
        }

        $type = $this->crmFollowupType($a['type'] ?? null);
        if ($type === null && trim((string) ($a['type'] ?? '')) !== '') {
            return [null, ['summary' => "Unknown follow-up type '{$a['type']}' — use lead, customer or invoice."]];
        }
        if ($creating && $type === null) {
            return [null, ['summary' => 'Follow-up type is required — lead, customer or invoice.']];
        }
        if ($type !== null) {
            $params['type'] = $type;
        }
        if (! $creating && trim((string) ($a['status'] ?? '')) !== '') {
            $st = $this->crmStatus($a['status'], ['scheduled', 'completed', 'cancelled', 'overdue']);
            if ($st === null) {
                return [null, ['summary' => "Unknown status '{$a['status']}' — use scheduled, completed, cancelled or overdue."]];
            }
            $params['status'] = $st;
        }

        $ref = trim((string) ($a['category'] ?? ''));
        if ($ref !== '') {
            $id = $this->crmCategoryResolve($ref);
            if (is_array($id)) {
                return [null, $id];
            }
            $params['category_id'] = $id;
        }
        $ref = trim((string) ($a['invoice'] ?? ''));
        if ($ref !== '') {
            $sale = $this->resolveSale($ref);
            if ($sale instanceof \App\Models\POSbot\Sale) {
                $params['sale_id'] = $sale->id;
            } elseif ($sale instanceof \Illuminate\Support\Collection) {
                return [null, ['summary' => "Several invoices match '{$ref}': "
                    . $sale->map(fn ($s) => $s->invoice_no)->implode(', ') . ' — which one?']];
            } else {
                return [null, ['summary' => "No invoice matching '{$ref}'."]];
            }
        }
        $ref = trim((string) ($a['assignee'] ?? $a['assigned'] ?? ''));
        if ($ref !== '') {
            $id = $this->crmUserResolve($ref);
            if (is_array($id)) {
                return [null, $id];
            }
            $params['assigned_to'] = $id;
            $params['_assignee_label'] = ", assigned to {$ref}";
        }

        if ($creating && ($a['recurring'] ?? false)) {
            $every = (int) ($a['every'] ?? 0);
            $unit = strtolower(trim((string) ($a['unit'] ?? '')));
            if ($every < 1 || ! in_array($unit, ['days', 'weeks', 'months'], true)) {
                return [null, ['summary' => "For a recurring follow-up give me 'every' (1–365) and 'unit' (days, weeks or months)."]];
            }
            $params['is_recurring'] = true;
            $params['recurrence_interval'] = $every;
            $params['recurrence_type'] = $unit;
        }

        $ref = trim((string) ($a['location'] ?? ''));
        if ($ref !== '') {
            $loc = $this->resolveTransferLocation($ref);
            if (is_array($loc)) {
                return [null, ['summary' => str_replace('{side}', 'location', $loc['summary'])]];
            }
            $params['branch_id'] = $loc === 0 ? null : $loc;
        }

        if ($creating) {
            $params['client_request_id'] = trim((string) ($a['client_request_id'] ?? '')) ?: 'assist-crm-' . \Illuminate\Support\Str::uuid();
        }
        return [$params, null];
    }

    // =====================================================================
    // Preview helpers — duplicate guard mirror + diffs + pending cache
    // =====================================================================

    /**
     * Mirror of ContactController::findDuplicates for the PREVIEW — same
     * normalization (lowercase email, punctuation-stripped phone), same
     * per-row PII masking (branch slice + view tier). The confirmed call
     * relays the controller's own duplicate list verbatim.
     */
    private function crmFindDuplicates(array $params, ?int $excludeId = null): string
    {
        $email = strtolower(trim((string) ($params['email'] ?? '')));
        $phone = str_replace([' ', '-', '+', '(', ')'], '', (string) ($params['mobile'] ?? ''));
        if ($email === '' && $phone === '') {
            return '';
        }
        $user = \Illuminate\Support\Facades\Auth::user();
        $viewAll = $user?->hasPermission('crm.view_all') ?? false;
        $accessible = \App\Support\BranchScope::accessibleIds();

        $found = \Modules\Crm\Models\CrmContact::withoutGlobalScopes()
            ->where('company_id', (int) session('current_company_id'))
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->where(function ($q) use ($email, $phone) {
                if ($email !== '') {
                    $q->orWhereRaw('LOWER(email) = ?', [$email]);
                }
                if ($phone !== '') {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(mobile,' ',''),'-',''),'+',''),'(',''),')','') = ?", [$phone]);
                }
            })->limit(5)->get();

        $names = $found->map(function ($c) use ($user, $viewAll, $accessible) {
            $inBranch = $accessible === null || $c->branch_id === null || in_array((int) $c->branch_id, $accessible, true);
            $visible = $inBranch && ($viewAll || $c->assigned_to === $user?->id || $c->created_by === $user?->id);
            return $visible ? (trim("{$c->first_name} {$c->last_name}") ?: $c->company_name) : 'a contact outside your visibility';
        })->values()->all();

        return $names ? 'DUPLICATE WARNING: same email/phone already used by ' . implode(', ', $names) . ' — the page will still allow it' : '';
    }

    private function crmContactDiffs($contact, array $params): array
    {
        $diffs = [];
        $labels = [
            'type' => 'type', 'contact_status' => 'status', 'first_name' => 'first name',
            'last_name' => 'last name', 'company_name' => 'company', 'email' => 'email',
            'mobile' => 'phone', 'alternate_number' => 'alternate phone', 'tax_number' => 'tax number',
            'prefix' => 'prefix', 'address_line_1' => 'address', 'address_line_2' => 'address line 2',
            'city' => 'city', 'state' => 'state', 'country' => 'country', 'zip_code' => 'zip',
            'custom_field1' => 'custom field 1', 'custom_field2' => 'custom field 2',
            'custom_field3' => 'custom field 3', 'custom_field4' => 'custom field 4',
        ];
        foreach ($labels as $key => $label) {
            if (! array_key_exists($key, $params)) {
                continue;
            }
            $new = $params[$key] === 'both' ? 'customer & supplier' : ($params[$key] ?: 'cleared');
            $diffs[] = "{$label} → {$new}";
        }
        if (array_key_exists('source_id', $params)) {
            $diffs[] = 'source → ' . (\Modules\Crm\Models\CrmSource::find($params['source_id'])?->name ?? '?');
        }
        if (array_key_exists('life_stage_id', $params)) {
            $diffs[] = 'stage → ' . (\Modules\Crm\Models\CrmLifeStage::find($params['life_stage_id'])?->name ?? '?');
        }
        if (array_key_exists('assigned_to', $params)) {
            $diffs[] = 'assignee → ' . (\App\Models\User::find($params['assigned_to'])?->name ?? '?');
        }
        if (array_key_exists('marketing_opt_in', $params)) {
            $diffs[] = 'marketing opt-in → ' . ($params['marketing_opt_in'] ? 'yes' : 'no');
        }
        if (! empty($params['unsubscribed'])) {
            $diffs[] = 'unsubscribed — campaigns stop';
        }
        if (array_key_exists('branch_id', $params)) {
            $diffs[] = 'location → ' . $this->crmBranchName($params['branch_id']);
        }
        return $diffs ?: ['no field changes detected'];
    }

    private function crmFollowupDiffs($followup, array $params): array
    {
        $diffs = [];
        foreach (['title' => 'title', 'description' => 'description', 'start_datetime' => 'starts', 'end_datetime' => 'ends'] as $key => $label) {
            if (isset($params[$key])) {
                $diffs[] = "{$label} → {$params[$key]}";
            }
        }
        if (isset($params['type'])) {
            $diffs[] = 'type → ' . $this->crmFollowupTypeLabel($params['type']);
        }
        if (isset($params['category_id'])) {
            $diffs[] = 'category → ' . (\Modules\Crm\Models\CrmFollowupCategory::find($params['category_id'])?->name ?? '?');
        }
        if (isset($params['contact_id'])) {
            $diffs[] = 'contact → ' . $this->crmContactName(\Modules\Crm\Models\CrmContact::find($params['contact_id'])?->toArray() ?? []);
        }
        if (isset($params['sale_id'])) {
            $diffs[] = 'linked invoice → ' . (\App\Models\POSbot\Sale::find($params['sale_id'])?->invoice_no ?? '?');
        }
        if (isset($params['assigned_to'])) {
            $diffs[] = 'assignee → ' . (\App\Models\User::find($params['assigned_to'])?->name ?? '?');
        }
        if (isset($params['status'])) {
            $diffs[] = 'status → ' . $this->posLabel($params['status']);
        }
        if (array_key_exists('branch_id', $params)) {
            $diffs[] = 'location → ' . $this->crmBranchName($params['branch_id']);
        }
        return $diffs ?: ['no field changes detected'];
    }

    /** Resolve a follow-up by title or contact name — same view tier. */
    private function crmFollowupResolve(string $ref): CrmFollowup|array
    {
        if ($ref === '') {
            return ['summary' => 'Which follow-up? Give me its title or the contact name.'];
        }
        $user = \Illuminate\Support\Facades\Auth::user();
        $found = CrmFollowup::query()
            ->leftJoin('crm_leads_and_customers as contacts', 'crm_followups.contact_id', '=', 'contacts.id')
            ->select('crm_followups.*')
            ->where(function ($q) use ($ref) {
                $q->where('crm_followups.title', 'like', "%{$ref}%")
                    ->orWhere('contacts.first_name', 'like', "%{$ref}%")
                    ->orWhere('contacts.last_name', 'like', "%{$ref}%")
                    ->orWhere('contacts.company_name', 'like', "%{$ref}%");
            })
            ->when(! $user?->hasPermission('crm.view_all'), fn ($q) =>
                $q->where(fn ($w) => $w->where('crm_followups.assigned_to', $user?->id ?? 0)
                    ->orWhere('crm_followups.created_by', $user?->id ?? 0)))
            ->orderByDesc('crm_followups.start_datetime')->limit(8)->get();
        return match (true) {
            $found->isEmpty() => ['summary' => "No follow-up matching '{$ref}' — crm_followups lists them."],
            $found->count() === 1 => $found->first(),
            default => ['summary' => "Several follow-ups match '{$ref}': "
                . $found->map(fn ($f) => $f->title . ' (' . substr((string) $f->start_datetime, 0, 10) . ')')->implode(', ') . ' — which one?'],
        };
    }

    /**
     * Preview + one-time token + cached replay args — the shared write
     * pattern. $target matches what the handler validates on resubmit.
     */
    private function crmPreview($user, string $tool, string $target, array $replayArgs, callable $describe, ?array $displayArgs = null): array
    {
        $token = self::issueConfirmToken($tool, $target, $user);
        Cache::put('assist-crm-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return [
            'summary' => $describe() . " Reply with confirmation to proceed (token {$token}).",
            'confirm_token' => $token,
            // The displayed replay may mask secrets; the cached arguments
            // above carry the real values for the server-side replay.
            'replay' => ($displayArgs ?? $replayArgs) + ['confirm_token' => $token],
        ];
    }

    /** Pending-write checker wired into AssistantService's replay chain. */
    public static function pendingCrmConfirmation($user): ?array
    {
        $pending = Cache::get('assist-crm-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id
            || (int) $token['company_id'] !== (int) session('current_company_id')
            || $token['tool'] !== $pending['tool']) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }
}
