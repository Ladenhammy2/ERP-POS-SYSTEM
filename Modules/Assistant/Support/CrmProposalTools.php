<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * CRM proposal workflow — draft create/update/status/delete plus the
 * external send. Every mutation previews first and lands only with a
 * one-time confirm_token; the real ProposalController keeps validation,
 * merge-tag rendering, branch/tenant scope, audit and idempotency
 * authoritative. The send dispatches a genuine email — the preview is
 * deliberately blunt about that. Output stays plain English.
 */
trait CrmProposalTools
{
    private const CRM_PROPOSAL_TOOLS = [
            'crm_proposal_templates' => [
                'description' => 'CRM → Proposals: the reusable proposal templates — subject, how many proposals each produced and whether it carries attachments. Use the subject as the template reference when creating a proposal. Read-only; requires crm.view.',
                'parameters' => [],
                'permission' => 'crm.view', 'module' => 'Crm', 'handler' => 't_crm_proposal_templates',
            ],
            'create_crm_proposal' => [
                'description' => 'CRM → Proposals: draft a proposal for a contact — subject and body text (merge tags like the contact name render automatically on save), optionally from a template, optionally linked to a proforma invoice. Lands as a draft — nothing is emailed. Previews first (confirm_token). Requires crm.proposals.manage.',
                'parameters' => [
                    'contact' => ['type' => 'string', 'required' => true, 'description' => 'Contact name or company'],
                    'subject' => ['type' => 'string', 'required' => true, 'description' => 'Proposal subject line'],
                    'body' => ['type' => 'string', 'required' => true, 'description' => 'The proposal text — merge tags render on save'],
                    'template' => ['type' => 'string', 'description' => 'Template subject to base it on'],
                    'proforma' => ['type' => 'string', 'description' => 'Proforma invoice number to link'],
                    'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" for company-level'],
                ],
                'permission' => 'crm.proposals.manage', 'module' => 'Crm', 'handler' => 't_create_crm_proposal',
            ],
            'update_crm_proposal' => [
                'description' => 'CRM → Proposals: edit a draft (or revised) proposal — subject, body, contact, template or linked proforma. Merges changes; unset fields stay. Sent/accepted/declined proposals can not be edited — change the status first. Previews the diff (confirm_token). Requires crm.proposals.manage.',
                'parameters' => [
                    'proposal' => ['type' => 'string', 'required' => true, 'description' => 'Proposal subject words or the contact name'],
                    'subject' => ['type' => 'string'],
                    'body' => ['type' => 'string'],
                    'contact' => ['type' => 'string', 'description' => 'Re-link to a different contact'],
                    'template' => ['type' => 'string', 'description' => 'Template subject'],
                    'proforma' => ['type' => 'string', 'description' => 'Proforma invoice number'],
                ],
                'permission' => 'crm.proposals.manage', 'module' => 'Crm', 'handler' => 't_update_crm_proposal',
            ],
            'update_crm_proposal_status' => [
                'description' => 'CRM → Proposals: record the proposal state — accepted, declined or revised when the client answers, draft to reopen. Marking "sent" only records the state (no email); send_crm_proposal is what actually emails the contact. Audited. Previews first (confirm_token). Requires crm.proposals.manage.',
                'parameters' => [
                    'proposal' => ['type' => 'string', 'required' => true, 'description' => 'Proposal subject words or the contact name'],
                    'status' => ['type' => 'string', 'required' => true, 'description' => 'draft | sent | accepted | declined | revised'],
                ],
                'permission' => 'crm.proposals.manage', 'module' => 'Crm', 'handler' => 't_update_crm_proposal_status',
            ],
            'send_crm_proposal' => [
                'description' => 'CRM → Proposals: email the proposal to the contact — a REAL message leaves this system and the proposal is marked sent. Optionally override the recipient address (audited) or advance the contact stage after sending. The preview states the recipient bluntly (confirm_token). Requires crm.proposals.manage.',
                'parameters' => [
                    'proposal' => ['type' => 'string', 'required' => true, 'description' => 'Proposal subject words or the contact name'],
                    'recipient' => ['type' => 'string', 'description' => 'Email address — defaults to the contact email on file'],
                    'advance stage' => ['type' => 'string', 'description' => 'Move the contact to this pipeline stage once sent (e.g. "Negotiation")'],
                ],
                'permission' => 'crm.proposals.manage', 'module' => 'Crm', 'handler' => 't_send_crm_proposal',
            ],
            'delete_crm_proposal' => [
                'description' => 'CRM → Proposals: delete a proposal permanently (the audit trail keeps who/when). Sent proposals can not be deleted — mark them declined or revised instead. Previews first (confirm_token). Requires crm.proposals.manage.',
                'parameters' => [
                    'proposal' => ['type' => 'string', 'required' => true, 'description' => 'Proposal subject words or the contact name'],
                ],
                'permission' => 'crm.proposals.manage', 'module' => 'Crm', 'handler' => 't_delete_crm_proposal',
            ],
        ];

    // =====================================================================
    // Read — template list
    // =====================================================================

    private function t_crm_proposal_templates(array $a, $user): array
    {
        $res = app(\Modules\Crm\Http\Controllers\ProposalTemplateController::class)->index();
        $rows = collect($res->getData(true)['data'] ?? [])->map(fn ($t) => [
            'subject' => $t['subject'] ?? '—',
            'used on' => (int) ($t['proposals_count'] ?? 0) . ' proposals',
            'attachments' => count((array) ($t['attachments'] ?? [])) ?: 'none',
        ])->values()->all();

        return [
            'summary' => $rows ? count($rows) . ' proposal template(s): ' . collect($rows)->pluck('subject')->implode(', ') . '.' : 'No proposal templates yet.',
            'data' => $rows,
        ];
    }

    // =====================================================================
    // Writes — drafts, status, delete
    // =====================================================================

    private function t_create_crm_proposal(array $a, $user): array
    {
        [$params, $err] = $this->crmProposalParams($a, creating: true);
        if (is_array($err)) {
            return $err;
        }
        $target = md5(json_encode(\Illuminate\Support\Arr::except($params, ['client_request_id'])));

        if (! self::confirmTokenValid($a, 'create_crm_proposal', $target, $user)) {
            $replay = \Illuminate\Support\Arr::except($a, ['confirm_token'])
                + ['client_request_id' => $params['client_request_id']];
            return $this->crmPreview($user, 'create_crm_proposal', $target, $replay, function () use ($params, $a) {
                return "About to draft proposal '{$params['subject']}' for {$a['contact']}"
                    . (! empty($params['template_id']) ? ' from a template' : '')
                    . (! empty($params['proforma_id']) ? ', linked to a proforma invoice' : '')
                    . ' — it stays a draft, nothing is emailed.';
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ProposalController::class)
            ->store(Request::create('/crm/api/proposals', 'POST', $params), app(\Modules\Crm\Services\ProposalMergeService::class)));
        if (is_array($res)) {
            return $res;
        }
        $p = $res->getData(true)['data'];
        return [
            'summary' => "Drafted proposal '{$p['subject']}' for " . $this->crmContactName($p['contact'] ?? [])
                . ' — still a draft, nothing was emailed.',
            'data' => $this->crmProposalRow($p),
        ];
    }

    private function t_update_crm_proposal(array $a, $user): array
    {
        $proposal = $this->crmProposalResolve(trim((string) ($a['proposal'] ?? '')));
        if (is_array($proposal)) {
            return $proposal;
        }
        if (! in_array($proposal->status, ['draft', 'revised'], true)) {
            return ['summary' => "Proposal '{$proposal->subject}' is {$this->posLabel($proposal->status)} — only drafts and revised proposals can be edited. Change the status first (update_crm_proposal_status)."];
        }
        [$params, $err] = $this->crmProposalParams($a, creating: false);
        if (is_array($err)) {
            return $err;
        }
        if (empty($params)) {
            return ['summary' => 'Nothing to change — give me at least one field to update.'];
        }
        $target = "{$proposal->id}:" . md5(json_encode($params));

        if (! self::confirmTokenValid($a, 'update_crm_proposal', $target, $user)) {
            $replay = \Illuminate\Support\Arr::except($a, ['confirm_token']);
            $diffs = $this->crmProposalDiffs($proposal, $params);
            return $this->crmPreview($user, 'update_crm_proposal', $target, $replay,
                fn () => "About to update proposal '{$proposal->subject}': " . implode('; ', $diffs) . '.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ProposalController::class)
            ->update(Request::create("/crm/api/proposals/{$proposal->id}", 'PUT', $params), $proposal->fresh(), app(\Modules\Crm\Services\ProposalMergeService::class)));
        if (is_array($res)) {
            return $res;
        }
        $p = $res->getData(true)['data'];
        return [
            'summary' => "Updated proposal '{$p['subject']}' — {$this->posLabel($p['status'])}.",
            'data' => $this->crmProposalRow($p),
        ];
    }

    private function t_update_crm_proposal_status(array $a, $user): array
    {
        $proposal = $this->crmProposalResolve(trim((string) ($a['proposal'] ?? '')));
        if (is_array($proposal)) {
            return $proposal;
        }
        $status = $this->crmStatus($a['status'] ?? null, ['draft', 'sent', 'accepted', 'declined', 'revised']);
        if ($status === null) {
            return ['summary' => "Unknown status '{$a['status']}' — use draft, sent, accepted, declined or revised."];
        }
        $target = "{$proposal->id}:{$status}";

        if (! self::confirmTokenValid($a, 'update_crm_proposal_status', $target, $user)) {
            return $this->crmPreview($user, 'update_crm_proposal_status', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => "About to mark proposal '{$proposal->subject}' as {$status} (currently {$this->posLabel($proposal->status)})"
                    . ($status === 'sent' ? ' — this only records the state, no email goes out; send_crm_proposal is what emails the contact' : '') . '.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ProposalController::class)
            ->updateStatus(Request::create("/crm/api/proposals/{$proposal->id}/status", 'PUT', ['status' => $status]), $proposal->fresh()));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Proposal '{$proposal->subject}' marked {$status}" . ($status === 'sent' ? ' — recorded only, no email was sent' : '') . '.'];
    }

    private function t_delete_crm_proposal(array $a, $user): array
    {
        $proposal = $this->crmProposalResolve(trim((string) ($a['proposal'] ?? '')));
        if (is_array($proposal)) {
            return $proposal;
        }
        if ($proposal->status === 'sent') {
            return ['summary' => "Proposal '{$proposal->subject}' is already sent — the page will not delete it. Mark it declined or revised instead (update_crm_proposal_status)."];
        }
        $target = "del:{$proposal->id}";

        if (! self::confirmTokenValid($a, 'delete_crm_proposal', $target, $user)) {
            return $this->crmPreview($user, 'delete_crm_proposal', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => "About to delete proposal '{$proposal->subject}'"
                    . ($proposal->contact ? ' for ' . $this->crmContactName($proposal->contact->toArray()) : '')
                    . ' permanently — marking it declined keeps the history if you would rather do that.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ProposalController::class)
            ->destroy($proposal->fresh()));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Proposal '{$proposal->subject}' deleted."];
    }

    // =====================================================================
    // Send — a real email leaves the system; the preview says so bluntly
    // =====================================================================

    private function t_send_crm_proposal(array $a, $user): array
    {
        $proposal = $this->crmProposalResolve(trim((string) ($a['proposal'] ?? '')));
        if (is_array($proposal)) {
            return $proposal;
        }
        $proposal->loadMissing('contact');

        $recipient = trim((string) ($a['recipient'] ?? '')) ?: trim((string) ($proposal->contact?->email ?? ''));
        if ($recipient === '') {
            return ['summary' => "No recipient — {$this->crmContactName($proposal->contact?->toArray() ?? [])} has no email on file. Give me a 'recipient' address or set one on the contact."];
        }
        $stored = trim((string) ($proposal->contact?->email ?? ''));
        $override = ! empty($a['recipient']) && $stored !== '' && strcasecmp($recipient, $stored) !== 0;

        $params = [];
        if (! empty($a['recipient'])) {
            $params['email'] = $recipient;
        }
        if ($override) {
            // The page makes the user tick "I understand this differs" —
            // the one-time confirmation below is that deliberate choice,
            // and the controller audits the override.
            $params['recipient_confirmed'] = true;
        }
        $stageNote = '';
        $stageRef = trim((string) ($a['advance stage'] ?? ''));
        if ($stageRef !== '') {
            $stageId = $this->crmStageResolve($stageRef);
            if (is_array($stageId)) {
                return $stageId;
            }
            $params['update_life_stage'] = true;
            $params['target_life_stage_id'] = $stageId;
            $stageNote = ", advancing the contact to the {$stageRef} stage";
        }
        $target = "send:{$proposal->id}:" . md5(json_encode($params));

        if (! self::confirmTokenValid($a, 'send_crm_proposal', $target, $user)) {
            return $this->crmPreview($user, 'send_crm_proposal', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => "⚠ This will email proposal '{$proposal->subject}' to {$recipient}"
                    . ($proposal->status === 'sent' ? ' — it was already marked sent, so this sends ANOTHER copy' : ' — a real message leaves this system and it is marked sent')
                    . ($override ? " — the address you gave differs from the contact's stored email ({$stored}), so confirming shares their details externally" : '')
                    . $stageNote . '.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ProposalController::class)
            ->send(Request::create("/crm/api/proposals/{$proposal->id}/send", 'POST', $params), $proposal->fresh()));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        return [
            'summary' => "Proposal '{$proposal->subject}' queued for delivery to {$recipient} and marked sent"
                . (! empty($params['update_life_stage']) ? " — the contact moved to {$stageRef}" : '') . '.',
            'data' => $this->crmProposalRow($body['data'] ?? []),
        ];
    }

    // =====================================================================
    // Payload building — English args → the page's request shape
    // =====================================================================

    /** Proposal create/update params. Returns [params, error?] */
    private function crmProposalParams(array $a, bool $creating): array
    {
        $params = [];

        $ref = trim((string) ($a['contact'] ?? ''));
        if ($creating && $ref === '') {
            return [null, ['summary' => 'Which contact is this proposal for?']];
        }
        if ($ref !== '') {
            $c = $this->crmContactResolve($ref);
            if (is_array($c)) {
                return [null, $c];
            }
            $params['contact_id'] = $c->id;
        }

        foreach (['subject', 'body'] as $key) {
            $v = trim((string) ($a[$key] ?? ''));
            if ($creating && $v === '') {
                return [null, ['summary' => "The proposal needs a {$key}."]];
            }
            if ($v !== '') {
                $params[$key] = $v;
            }
        }

        $ref = trim((string) ($a['template'] ?? ''));
        if ($ref !== '') {
            $id = $this->crmProposalTemplateResolve($ref);
            if (is_array($id)) {
                return [null, $id];
            }
            $params['template_id'] = $id;
        }

        $ref = trim((string) ($a['proforma'] ?? ''));
        if ($ref !== '') {
            $doc = $this->resolveProforma($ref);
            if ($doc instanceof \App\Models\POSbot\Proforma) {
                $params['proforma_id'] = $doc->id;
            } elseif ($doc instanceof \Illuminate\Support\Collection) {
                return [null, ['summary' => "Several proformas match '{$ref}': "
                    . $doc->map(fn ($p) => $p->proforma_number)->implode(', ') . ' — which one?']];
            } else {
                return [null, ['summary' => "No proforma matching '{$ref}'."]];
            }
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

    private function crmProposalDiffs($proposal, array $params): array
    {
        $diffs = [];
        if (isset($params['subject'])) {
            $diffs[] = "subject → {$params['subject']}";
        }
        if (isset($params['body'])) {
            $diffs[] = 'body → replaced (' . strlen($params['body']) . ' characters)';
        }
        if (isset($params['contact_id'])) {
            $diffs[] = 'contact → ' . $this->crmContactName(\Modules\Crm\Models\CrmContact::find($params['contact_id'])?->toArray() ?? []);
        }
        if (array_key_exists('template_id', $params)) {
            $diffs[] = 'template → ' . (\Modules\Crm\Models\CrmProposalTemplate::find($params['template_id'])?->subject ?? 'none');
        }
        if (array_key_exists('proforma_id', $params)) {
            $diffs[] = 'linked proforma → ' . (\App\Models\POSbot\Proforma::find($params['proforma_id'])?->proforma_number ?? 'none');
        }
        if (array_key_exists('branch_id', $params)) {
            $diffs[] = 'location → ' . $this->crmBranchName($params['branch_id']);
        }
        return $diffs ?: ['no field changes detected'];
    }

    private function crmProposalTemplateResolve(string $ref): int|array
    {
        $exact = \Modules\Crm\Models\CrmProposalTemplate::whereRaw('LOWER(subject) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact->id;
        }
        $found = \Modules\Crm\Models\CrmProposalTemplate::where('subject', 'like', "%{$ref}%")->orderBy('id')->limit(8)->get();
        return match (true) {
            $found->isEmpty() => ['summary' => "No proposal template matching '{$ref}' — crm_proposal_templates lists them."],
            $found->count() === 1 => $found->first()->id,
            default => ['summary' => "Several templates match '{$ref}': " . $found->pluck('subject')->implode(', ') . ' — which one?'],
        };
    }
}
