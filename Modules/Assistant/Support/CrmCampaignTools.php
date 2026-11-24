<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * CRM campaign workflow — create drafts, schedule blasts, edit, launch,
 * cancel and delete. Every mutation previews first and lands only with
 * a one-time confirm_token; the real CampaignController keeps company-
 * level gating, consent filtering, idempotency and audit authoritative.
 * Launch queues REAL messages to REAL people — the preview states the
 * estimated opted-in audience bluntly. Output stays plain English.
 */
trait CrmCampaignTools
{
    private const CRM_CAMPAIGN_TOOLS = [
        'create_crm_campaign' => [
            'description' => 'CRM → Campaigns: create a bulk email or SMS campaign — name, channel, audience (all leads / all customers / by source / by stage / picked contacts), subject (required for email), message body. Defaults to a draft; "scheduled for" queues it for that time, "launch now" starts sending on confirm. Only opted-in contacts are mailed. Previews first (confirm_token). Requires crm.campaigns.manage and unrestricted (company-wide) access.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'channel' => ['type' => 'string', 'required' => true, 'description' => 'email | sms'],
                'audience' => ['type' => 'string', 'required' => true, 'description' => 'all leads | all customers | by source | by stage | picked contacts'],
                'sources' => ['type' => 'string', 'description' => 'Comma-separated source names (audience "by source")'],
                'stages' => ['type' => 'string', 'description' => 'Comma-separated pipeline stage names (audience "by stage")'],
                'contacts' => ['type' => 'string', 'description' => 'Comma-separated contact names (audience "picked contacts")'],
                'subject' => ['type' => 'string', 'description' => 'Email subject — required for email campaigns'],
                'message' => ['type' => 'string', 'required' => true, 'description' => 'The message body'],
                'scheduled for' => ['type' => 'string', 'description' => 'Date-time "Y-m-d H:i" — queues it for then'],
                'launch now' => ['type' => 'boolean', 'description' => 'Start sending immediately on confirm'],
            ],
            'permission' => 'crm.campaigns.manage', 'module' => 'Crm', 'handler' => 't_create_crm_campaign',
        ],
        'update_crm_campaign' => [
            'description' => 'CRM → Campaigns: edit a draft or scheduled campaign — name, channel, audience, subject, message or scheduled time. Merges changes; unset fields stay. Sending/completed campaigns can not be edited. Previews the diff (confirm_token). Requires crm.campaigns.manage.',
            'parameters' => [
                'campaign' => ['type' => 'string', 'required' => true, 'description' => 'Campaign name'],
                'name' => ['type' => 'string'],
                'channel' => ['type' => 'string', 'description' => 'email | sms'],
                'audience' => ['type' => 'string', 'description' => 'all leads | all customers | by source | by stage | picked contacts'],
                'sources' => ['type' => 'string'], 'stages' => ['type' => 'string'],
                'contacts' => ['type' => 'string', 'description' => 'Comma-separated contact names'],
                'subject' => ['type' => 'string'], 'message' => ['type' => 'string'],
                'scheduled for' => ['type' => 'string', 'description' => 'New scheduled date-time'],
            ],
            'permission' => 'crm.campaigns.manage', 'module' => 'Crm', 'handler' => 't_update_crm_campaign',
        ],
        'launch_crm_campaign' => [
            'description' => 'CRM → Campaigns: launch a draft or scheduled campaign — REAL emails/texts are queued to every opted-in contact in the audience and the sender drains them. This is the external side-effect: the preview states the estimated recipient count bluntly (confirm_token). Requires crm.campaigns.manage.',
            'parameters' => [
                'campaign' => ['type' => 'string', 'required' => true, 'description' => 'Campaign name'],
            ],
            'permission' => 'crm.campaigns.manage', 'module' => 'Crm', 'handler' => 't_launch_crm_campaign',
        ],
        'cancel_crm_campaign' => [
            'description' => 'CRM → Campaigns: pull a scheduled campaign back to draft — its pending queue is discarded and nothing else goes out. Only scheduled campaigns cancel. Previews first (confirm_token). Requires crm.campaigns.manage.',
            'parameters' => [
                'campaign' => ['type' => 'string', 'required' => true, 'description' => 'Campaign name'],
            ],
            'permission' => 'crm.campaigns.manage', 'module' => 'Crm', 'handler' => 't_cancel_crm_campaign',
        ],
        'delete_crm_campaign' => [
            'description' => 'CRM → Campaigns: delete a draft campaign permanently. Scheduled campaigns must be cancelled back to draft first; sent campaigns are kept as the delivery record. Previews first (confirm_token). Requires crm.campaigns.manage.',
            'parameters' => [
                'campaign' => ['type' => 'string', 'required' => true, 'description' => 'Campaign name'],
            ],
            'permission' => 'crm.campaigns.manage', 'module' => 'Crm', 'handler' => 't_delete_crm_campaign',
        ],
    ];

    // =====================================================================
    // Create / update
    // =====================================================================

    private function t_create_crm_campaign(array $a, $user): array
    {
        if ($restricted = $this->crmCampaignWideCheck()) {
            return $restricted;
        }
        [$params, $audLabel, $err] = $this->crmCampaignParams($a, creating: true);
        if (is_array($err)) {
            return $err;
        }
        $target = md5(json_encode(\Illuminate\Support\Arr::except($params, ['client_request_id'])));

        if (! self::confirmTokenValid($a, 'create_crm_campaign', $target, $user)) {
            $replay = \Illuminate\Support\Arr::except($a, ['confirm_token'])
                + ['client_request_id' => $params['client_request_id']];
            $estimate = $this->crmAudienceEstimate($params['target_type'], $params['target_filter'] ?? [], $params['campaign_type']);
            return $this->crmPreview($user, 'create_crm_campaign', $target, $replay, function () use ($params, $audLabel, $estimate) {
                $when = ! empty($params['scheduled_at'])
                    ? ' — it is scheduled to go out at ' . substr((string) $params['scheduled_at'], 0, 16)
                    : (! empty($params['launch'])
                        ? ' — ⚠ and it STARTS SENDING to real people as soon as you confirm'
                        : ' — it stays a draft, nothing is queued');
                return "About to create {$params['campaign_type']} campaign '{$params['name']}' — audience {$audLabel}"
                    . " (~{$estimate} opted-in recipients)" . $when . '.';
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\CampaignController::class)
            ->store(Request::create('/crm/api/campaigns', 'POST', $params), app(\Modules\Crm\Services\CampaignDispatchService::class)));
        if (is_array($res)) {
            return $res;
        }
        $c = $res->getData(true)['data'];
        $queued = ! empty($params['launch'])
            ? \Modules\Crm\Models\CrmCampaignLog::withoutGlobalScopes()->where('campaign_id', $c['id'])->count()
            : null;
        return [
            'summary' => "Created {$c['campaign_type']} campaign '{$c['name']}' — {$this->posLabel($c['status'])}"
                . (! empty($params['scheduled_at']) ? ' for ' . substr((string) $c['scheduled_at'], 0, 16) : '')
                . ($queued !== null ? " — {$queued} messages queued to real contacts" : ' — nothing is queued') . '.',
            'data' => $this->crmCampaignRow($c),
        ];
    }

    private function t_update_crm_campaign(array $a, $user): array
    {
        if ($restricted = $this->crmCampaignWideCheck()) {
            return $restricted;
        }
        $campaign = $this->crmCampaignResolve(trim((string) ($a['campaign'] ?? '')));
        if (is_array($campaign)) {
            return $campaign;
        }
        if (! in_array($campaign->status, ['draft', 'scheduled'], true)) {
            return ['summary' => "Campaign '{$campaign->name}' is {$this->posLabel($campaign->status)} — only drafts and scheduled campaigns can be edited."];
        }
        [$params, $audLabel, $err] = $this->crmCampaignParams($a, creating: false);
        if (is_array($err)) {
            return $err;
        }
        if (empty($params)) {
            return ['summary' => 'Nothing to change — give me at least one field to update.'];
        }
        $target = "{$campaign->id}:" . md5(json_encode($params));

        if (! self::confirmTokenValid($a, 'update_crm_campaign', $target, $user)) {
            $replay = \Illuminate\Support\Arr::except($a, ['confirm_token']);
            $diffs = $this->crmCampaignDiffs($campaign, $params);
            return $this->crmPreview($user, 'update_crm_campaign', $target, $replay,
                fn () => "About to update campaign '{$campaign->name}': " . implode('; ', $diffs) . '.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\CampaignController::class)
            ->update(Request::create("/crm/api/campaigns/{$campaign->id}", 'PUT', $params), $campaign->fresh()));
        if (is_array($res)) {
            return $res;
        }
        $c = $res->getData(true)['data'];
        return [
            'summary' => "Updated campaign '{$c['name']}' — {$this->posLabel($c['status'])}.",
            'data' => $this->crmCampaignRow($c),
        ];
    }

    // =====================================================================
    // Launch / cancel / delete — the external side-effect and its undo
    // =====================================================================

    private function t_launch_crm_campaign(array $a, $user): array
    {
        if ($restricted = $this->crmCampaignWideCheck()) {
            return $restricted;
        }
        $campaign = $this->crmCampaignResolve(trim((string) ($a['campaign'] ?? '')));
        if (is_array($campaign)) {
            return $campaign;
        }
        if (! in_array($campaign->status, ['draft', 'scheduled'], true)) {
            return ['summary' => "Campaign '{$campaign->name}' already launched — it is {$this->posLabel($campaign->status)}."];
        }
        $estimate = $this->crmAudienceEstimate($campaign->target_type, (array) $campaign->target_filter, $campaign->campaign_type);
        $target = "launch:{$campaign->id}";

        if (! self::confirmTokenValid($a, 'launch_crm_campaign', $target, $user)) {
            return $this->crmPreview($user, 'launch_crm_campaign', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => "⚠ This launches {$campaign->campaign_type} campaign '{$campaign->name}' — REAL "
                    . ($campaign->campaign_type === 'email' ? 'emails' : 'text messages')
                    . " get queued to ~{$estimate} opted-in contacts"
                    . ($campaign->scheduled_at ? ' and go out at ' . substr((string) $campaign->scheduled_at, 0, 16) : ' and the sender starts on the next run')
                    . '. Contacts who never opted in or unsubscribed are skipped automatically.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\CampaignController::class)
            ->launch($campaign->fresh(), app(\Modules\Crm\Services\CampaignDispatchService::class)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $queued = \Modules\Crm\Models\CrmCampaignLog::withoutGlobalScopes()
            ->where('campaign_id', $campaign->id)->where('delivery_status', 'pending')->count();
        return [
            'summary' => ($body['message'] ?? "Campaign '{$campaign->name}' launched")
                . " {$queued} messages are now in the send queue — delivery analytics track on the campaign card.",
            'data' => $this->crmCampaignRow($body['data'] ?? []),
        ];
    }

    private function t_cancel_crm_campaign(array $a, $user): array
    {
        if ($restricted = $this->crmCampaignWideCheck()) {
            return $restricted;
        }
        $campaign = $this->crmCampaignResolve(trim((string) ($a['campaign'] ?? '')));
        if (is_array($campaign)) {
            return $campaign;
        }
        if ($campaign->status !== 'scheduled') {
            return ['summary' => "Campaign '{$campaign->name}' is {$this->posLabel($campaign->status)} — only scheduled campaigns can be cancelled."];
        }
        $pending = $campaign->logs()->where('delivery_status', 'pending')->count();
        $target = "cancel:{$campaign->id}";

        if (! self::confirmTokenValid($a, 'cancel_crm_campaign', $target, $user)) {
            return $this->crmPreview($user, 'cancel_crm_campaign', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => "About to pull campaign '{$campaign->name}' back to draft — {$pending} queued message(s) are discarded and nothing goes out. Relaunching rebuilds the audience fresh.");
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\CampaignController::class)
            ->cancel($campaign->fresh()));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Campaign '{$campaign->name}' pulled back to draft — the queue was discarded."];
    }

    private function t_delete_crm_campaign(array $a, $user): array
    {
        if ($restricted = $this->crmCampaignWideCheck()) {
            return $restricted;
        }
        $campaign = $this->crmCampaignResolve(trim((string) ($a['campaign'] ?? '')));
        if (is_array($campaign)) {
            return $campaign;
        }
        if ($campaign->status !== 'draft') {
            return ['summary' => "Campaign '{$campaign->name}' is {$this->posLabel($campaign->status)} — only drafts can be deleted"
                . ($campaign->status === 'scheduled' ? '; cancel it back to draft first' : '; sent campaigns stay as the delivery record') . '.'];
        }
        $target = "del:{$campaign->id}";

        if (! self::confirmTokenValid($a, 'delete_crm_campaign', $target, $user)) {
            return $this->crmPreview($user, 'delete_crm_campaign', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => "About to delete draft campaign '{$campaign->name}' permanently.");
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\CampaignController::class)
            ->destroy($campaign->fresh()));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Campaign '{$campaign->name}' deleted."];
    }

    // =====================================================================
    // Payload building — English args → the page's request shape
    // =====================================================================

    /** Campaign create/update params. Returns [params, audienceLabel, error?] */
    private function crmCampaignParams(array $a, bool $creating): array
    {
        $params = [];

        $name = trim((string) ($a['name'] ?? ''));
        if ($creating && $name === '') {
            return [null, null, ['summary' => 'The campaign needs a name.']];
        }
        if ($name !== '') {
            $params['name'] = $name;
        }

        $channel = strtolower(trim((string) ($a['channel'] ?? $a['type'] ?? '')));
        $channelMap = ['email' => 'email', 'e-mail' => 'email', 'mail' => 'email', 'sms' => 'sms', 'text' => 'sms', 'text message' => 'sms'];
        $ctype = $channelMap[$channel] ?? null;
        if ($ctype === null && $channel !== '') {
            return [null, null, ['summary' => "Unknown channel '{$channel}' — use email or sms."]];
        }
        if ($creating && $ctype === null) {
            return [null, null, ['summary' => 'Which channel — email or sms?']];
        }
        if ($ctype !== null) {
            $params['campaign_type'] = $ctype;
        }

        // Audience → target_type + the whitelist filter.
        $audLabel = null;
        $aud = strtolower(trim((string) ($a['audience'] ?? $a['target'] ?? '')));
        if ($creating && $aud === '') {
            return [null, null, ['summary' => 'Who gets it — all leads, all customers, by source, by stage or picked contacts?']];
        }
        if ($aud !== '') {
            [$targetType, $label, $err] = $this->crmCampaignAudience($aud, $a);
            if (is_array($err)) {
                return [null, null, $err];
            }
            $params['target_type'] = $targetType;
            $params['target_filter'] = $label['filter'];
            $audLabel = $label['label'];
        } elseif ($creating) {
            $params['target_type'] = 'all_leads';
            $params['target_filter'] = [];
            $audLabel = 'all leads';
        }

        $subject = trim((string) ($a['subject'] ?? ''));
        if ($subject !== '') {
            $params['subject'] = $subject;
        }
        $effectiveChannel = $params['campaign_type'] ?? null;
        if ($creating && $effectiveChannel === 'email' && $subject === '') {
            return [null, null, ['summary' => 'Email campaigns need a subject line.']];
        }

        $body = trim((string) ($a['message'] ?? $a['body'] ?? ''));
        if ($creating && $body === '') {
            return [null, null, ['summary' => 'What does the message say? Give me the body text.']];
        }
        if ($body !== '') {
            $params['message_body'] = $body;
        }

        $when = trim((string) ($a['scheduled for'] ?? $a['schedule'] ?? $a['scheduled_at'] ?? ''));
        if ($when !== '') {
            $params['scheduled_at'] = $when;
            if ($creating) {
                $params['launch'] = true; // armed — the page drains it when due
            }
        }
        if ($creating && ! empty($a['launch now'] ?? $a['launch'] ?? null)) {
            $params['launch'] = true;
        }

        if ($creating) {
            $params['client_request_id'] = trim((string) ($a['client_request_id'] ?? '')) ?: 'assist-crm-' . \Illuminate\Support\Str::uuid();
            $audLabel ??= $this->crmCampaignAudienceLabel($params['target_type'], $params['target_filter'] ?? []);
        }
        return [$params, $audLabel ?? 'its configured audience', null];
    }

    /** Audience word → [target_type, [filter, label], error?] */
    private function crmCampaignAudience(string $aud, array $a): array
    {
        $aud = str_replace(['-', '_'], ' ', $aud);
        if (in_array($aud, ['all leads', 'leads', 'every lead'], true)) {
            return ['all_leads', ['filter' => [], 'label' => 'all leads'], null];
        }
        if (in_array($aud, ['all customers', 'customers', 'every customer'], true)) {
            return ['all_customers', ['filter' => [], 'label' => 'all customers'], null];
        }
        if (in_array($aud, ['by source', 'source', 'source wise', 'by lead source'], true)) {
            $refs = $this->crmCsvRefs($a['sources'] ?? '');
            if ($refs === []) {
                return [null, null, ['summary' => 'Which sources? Give me comma-separated source names in "sources".']];
            }
            $ids = []; $names = [];
            foreach ($refs as $ref) {
                $id = $this->crmSourceResolve($ref);
                if (is_array($id)) {
                    return [null, null, $id];
                }
                $ids[] = $id; $names[] = $ref;
            }
            return ['source_wise', ['filter' => ['source_ids' => $ids], 'label' => 'contacts from source(s) ' . implode(', ', $names)], null];
        }
        if (in_array($aud, ['by stage', 'stage', 'life stage wise', 'by life stage', 'by pipeline stage'], true)) {
            $refs = $this->crmCsvRefs($a['stages'] ?? '');
            if ($refs === []) {
                return [null, null, ['summary' => 'Which stages? Give me comma-separated stage names in "stages".']];
            }
            $ids = []; $names = [];
            foreach ($refs as $ref) {
                $id = $this->crmStageResolve($ref);
                if (is_array($id)) {
                    return [null, null, $id];
                }
                $ids[] = $id; $names[] = $ref;
            }
            return ['life_stage_wise', ['filter' => ['life_stage_ids' => $ids], 'label' => 'contacts in stage(s) ' . implode(', ', $names)], null];
        }
        if (in_array($aud, ['picked contacts', 'custom group', 'custom', 'selected contacts', 'picked'], true)) {
            $refs = $this->crmCsvRefs($a['contacts'] ?? '');
            if ($refs === []) {
                return [null, null, ['summary' => 'Which contacts? Give me comma-separated names in "contacts".']];
            }
            $ids = []; $names = [];
            foreach ($refs as $ref) {
                $c = $this->crmContactResolve($ref);
                if (is_array($c)) {
                    return [null, null, $c];
                }
                $ids[] = $c->id; $names[] = $this->crmContactName($c->toArray());
            }
            return ['custom_group', ['filter' => ['contact_ids' => $ids], 'label' => 'picked contacts ' . implode(', ', $names)], null];
        }
        return [null, null, ['summary' => "Unknown audience '{$aud}' — use all leads, all customers, by source, by stage or picked contacts."]];
    }

    private function crmCsvRefs($raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter(array_map(fn ($v) => trim((string) $v), $raw)));
        }
        return array_values(array_filter(array_map('trim', explode(',', (string) $raw))));
    }

    private function crmCampaignAudienceLabel(string $targetType, array $filter): string
    {
        return match ($targetType) {
            'all_leads' => 'all leads',
            'all_customers' => 'all customers',
            'source_wise' => 'contacts by source',
            'life_stage_wise' => 'contacts by stage',
            'custom_group' => 'picked contacts (' . count($filter['contact_ids'] ?? []) . ')',
            default => $targetType,
        };
    }

    /**
     * Mirror of CampaignDispatchService::resolveTargets for the preview —
     * same consent gate (opted-in, not unsubscribed, not inactive) and the
     * same address presence rule the queue applies. Counts what would
     * actually be queued.
     */
    private function crmAudienceEstimate(string $targetType, array $filter, string $channel): int
    {
        $q = \Modules\Crm\Models\CrmContact::withoutGlobalScopes()
            ->where('company_id', (int) session('current_company_id'))
            ->where('contact_status', '!=', 'inactive')
            ->where('marketing_opt_in', true)
            ->whereNull('unsubscribed_at');
        match ($targetType) {
            'all_leads' => $q->where('type', 'lead'),
            'all_customers' => $q->whereIn('type', ['customer', 'both']),
            'source_wise' => $q->whereIn('source_id', (array) ($filter['source_ids'] ?? [])),
            'life_stage_wise' => $q->whereIn('life_stage_id', (array) ($filter['life_stage_ids'] ?? [])),
            'custom_group' => $q->whereIn('id', (array) ($filter['contact_ids'] ?? [])),
            default => null,
        };
        $addr = $channel === 'email' ? 'email' : 'mobile';
        return $q->whereNotNull($addr)->where($addr, '!=', '')->count();
    }

    private function crmCampaignDiffs($campaign, array $params): array
    {
        $diffs = [];
        if (isset($params['name'])) {
            $diffs[] = "name → {$params['name']}";
        }
        if (isset($params['campaign_type'])) {
            $diffs[] = 'channel → ' . $params['campaign_type'];
        }
        if (isset($params['target_type'])) {
            $diffs[] = 'audience → ' . $this->crmCampaignAudienceLabel($params['target_type'], $params['target_filter'] ?? []);
        }
        if (isset($params['subject'])) {
            $diffs[] = "subject → {$params['subject']}";
        }
        if (isset($params['message_body'])) {
            $diffs[] = 'message → replaced (' . strlen($params['message_body']) . ' characters)';
        }
        if (array_key_exists('scheduled_at', $params)) {
            $diffs[] = 'scheduled for → ' . ($params['scheduled_at'] ?: 'unscheduled');
        }
        return $diffs ?: ['no field changes detected'];
    }

    /** Company-wide gate mirror — campaigns are unrestricted-user only. */
    private function crmCampaignWideCheck(): ?array
    {
        if (\App\Support\BranchScope::accessibleIds() !== null) {
            return ['summary' => 'Campaigns are company-wide — a branch-scoped account cannot manage them. Ask an unrestricted user.'];
        }
        return null;
    }
}
