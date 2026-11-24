<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Modules\Crm\Models\CrmCampaign;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmFollowupCategory;
use Modules\Crm\Models\CrmLifeStage;
use Modules\Crm\Models\CrmProposal;
use Modules\Crm\Models\CrmSource;

/**
 * CRM — every read surface, replayed through the real controllers so the
 * crm.view_all visibility tier (assigned/created-only without it), branch
 * scoping, sorting and pagination are all the page's own.
 *
 * Covered: dashboard KPIs + pipeline, contacts list/detail, follow-ups,
 * proposals list/detail, campaigns list/detail + delivery analytics, the
 * three CRM reports (follow-up matrix, conversion by source, pipeline)
 * and the metadata lists (lead sources, life stages, follow-up
 * categories). Writes are a later phase — every tool here is read-only.
 *
 * English contract: contact types ("lead", "customer & supplier"),
 * follow-up types ("invoice follow-up"), campaign audiences ("a
 * hand-picked group") and all statuses render in words; internal keys
 * (source_id, life_stage_id, assigned_to, target_type, delivery_status)
 * never appear. PII the page hides stays hidden: unsubscribe tokens,
 * anonymization hashes and recipient addresses are stripped from output;
 * phone/email appear exactly as the page shows them (the crm.export
 * masking tier applies to bulk exports, not reads).
 */
trait CrmReadTools
{
    private const CRM_READ_TOOLS = [
        'crm_dashboard' => [
            'description' => 'CRM → Dashboard: the pipeline snapshot — deals per life stage plus the headline numbers (total leads, customers, contacts converted this month, follow-ups due today, overdue follow-ups, open proposals). Honors the view-all tier — a scoped user sees their own slice. Read-only; requires crm.view.',
            'parameters' => [],
            'permission' => 'crm.view', 'module' => 'Crm', 'handler' => 't_crm_dashboard',
        ],
        'crm_contacts' => [
            'description' => 'CRM → Contacts: the leads & customers list — search and filter by type (lead / customer / supplier / both), source, pipeline stage, assigned user, status (active / inactive / converted), location, free-text search (name, company, email, phone, source, stage, assignee), sort and page. Without the view-all grant the list is automatically limited to contacts the user created or is assigned to. Read-only; requires crm.view.',
            'parameters' => [
                'type' => ['type' => 'string', 'description' => 'lead | customer | supplier | both'],
                'source' => ['type' => 'string', 'description' => 'Lead source name'],
                'stage' => ['type' => 'string', 'description' => 'Life stage / pipeline stage name'],
                'assigned' => ['type' => 'string', 'description' => 'Assigned user name'],
                'status' => ['type' => 'string', 'description' => 'active | inactive | converted'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code'],
                'search' => ['type' => 'string', 'description' => 'Name, company, email, phone, source, stage or assignee'],
                'sort' => ['type' => 'string', 'description' => 'name | company | type | source | stage | assigned | mobile | email — prefix with - for descending'],
                'page' => ['type' => 'integer', 'description' => 'Page number (25 per page)'],
            ],
            'permission' => 'crm.view', 'module' => 'Crm', 'handler' => 't_crm_contacts',
        ],
        'crm_contact' => [
            'description' => 'CRM → Contacts: the full contact card — profile (name, company, email, phones, tax number, address), source, pipeline stage, assignee, marketing opt-in / unsubscribe state, linked POS customer or supplier, portal login, the recent follow-ups and proposals, and — for converted contacts — their sales invoices with balances. Look up by name, company, email or phone. Read-only; requires crm.view.',
            'parameters' => [
                'contact' => ['type' => 'string', 'required' => true, 'description' => 'Name, company name, email or phone'],
            ],
            'permission' => 'crm.view', 'module' => 'Crm', 'handler' => 't_crm_contact',
        ],
        'crm_followups' => [
            'description' => 'CRM → Follow-ups: the activity list — scheduled calls, meetings and invoice chases. Filter by contact, assignee, status (scheduled / completed / cancelled / overdue), type (lead / customer / invoice follow-up), category, location, date window, search, sort and page. Without view-all you see your own follow-ups only — same as the page. Read-only; requires crm.view.',
            'parameters' => [
                'contact' => ['type' => 'string', 'description' => 'Contact name or company'],
                'assigned' => ['type' => 'string', 'description' => 'Assigned user name'],
                'status' => ['type' => 'string', 'description' => 'scheduled | completed | cancelled | overdue'],
                'type' => ['type' => 'string', 'description' => 'lead | customer | invoice (follow-up type)'],
                'category' => ['type' => 'string', 'description' => 'Follow-up category name'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code'],
                'from' => ['type' => 'string', 'description' => 'Start of date window Y-m-d'],
                'to' => ['type' => 'string', 'description' => 'End of date window Y-m-d'],
                'search' => ['type' => 'string', 'description' => 'Title, description, contact, category, assignee or invoice no'],
                'sort' => ['type' => 'string', 'description' => 'title | contact | type | category | start | end | invoice | assignee | status — prefix with - for descending'],
                'page' => ['type' => 'integer', 'description' => 'Page number'],
            ],
            'permission' => 'crm.view', 'module' => 'Crm', 'handler' => 't_crm_followups',
        ],
        'crm_proposals' => [
            'description' => 'CRM → Proposals: the formal-offer list — subject, contact, template and state (draft / sent / accepted / declined / revised). Filter by contact, status, location, search, sort and page. Without view-all you see your own proposals only. Read-only; requires crm.view.',
            'parameters' => [
                'contact' => ['type' => 'string', 'description' => 'Contact name or company'],
                'status' => ['type' => 'string', 'description' => 'draft | sent | accepted | declined | revised'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code'],
                'search' => ['type' => 'string', 'description' => 'Subject or contact fragment'],
                'page' => ['type' => 'integer', 'description' => 'Page number'],
            ],
            'permission' => 'crm.view', 'module' => 'Crm', 'handler' => 't_crm_proposals',
        ],
        'crm_proposal' => [
            'description' => 'CRM → Proposals: one proposal in full — subject, contact, template, state, the rendered body, linked proforma invoice, attachments, sent date and creator. Look up by subject words or contact name. Read-only; requires crm.view.',
            'parameters' => [
                'proposal' => ['type' => 'string', 'required' => true, 'description' => 'Subject words or the contact name'],
            ],
            'permission' => 'crm.view', 'module' => 'Crm', 'handler' => 't_crm_proposal',
        ],
        'crm_campaigns' => [
            'description' => 'CRM → Campaigns: the bulk-send list — name, channel (email / SMS), audience, recipient/sent/failed/pending counts, state (draft / scheduled / sending / completed / cancelled), scheduled time and creator. Filter by status, channel, search, page. Read-only; requires crm.view.',
            'parameters' => [
                'status' => ['type' => 'string', 'description' => 'draft | scheduled | sending | completed | cancelled'],
                'channel' => ['type' => 'string', 'description' => 'email | sms'],
                'search' => ['type' => 'string', 'description' => 'Name or subject fragment'],
                'page' => ['type' => 'integer', 'description' => 'Page number'],
            ],
            'permission' => 'crm.view', 'module' => 'Crm', 'handler' => 't_crm_campaigns',
        ],
        'crm_campaign' => [
            'description' => 'CRM → Campaigns: one campaign in detail — the card plus delivery analytics (total, pending, sent, failed, bounced) and the recent delivery log (who it went to, state, when, failure reason). Look up by name. Read-only; requires crm.view.',
            'parameters' => [
                'campaign' => ['type' => 'string', 'required' => true, 'description' => 'Campaign name'],
            ],
            'permission' => 'crm.view', 'module' => 'Crm', 'handler' => 't_crm_campaign',
        ],
        'crm_followup_matrix' => [
            'description' => 'CRM → Reports: the follow-up matrix — per-user totals of scheduled / completed / overdue / cancelled follow-ups inside a date window. The team-productivity view. Optional location filter. Read-only; requires crm.reports.view.',
            'parameters' => [
                'from' => ['type' => 'string', 'description' => 'Start date Y-m-d (default: start of this month)'],
                'to' => ['type' => 'string', 'description' => 'End date Y-m-d (default: today)'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level only'],
            ],
            'permission' => 'crm.reports.view', 'module' => 'Crm', 'handler' => 't_crm_followup_matrix',
        ],
        'crm_conversion_report' => [
            'description' => 'CRM → Reports: conversion by lead source — total contacts, how many converted to customers, and the conversion rate per source. Shows which channel actually produces customers. Optional location filter. Read-only; requires crm.reports.view.',
            'parameters' => [
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level only'],
            ],
            'permission' => 'crm.reports.view', 'module' => 'Crm', 'handler' => 't_crm_conversion_report',
        ],
        'crm_pipeline_report' => [
            'description' => 'CRM → Reports: the pipeline funnel — open deal count per life stage in display order. The same numbers as the dashboard Kanban. Optional location filter. Read-only; requires crm.reports.view.',
            'parameters' => [
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level only'],
            ],
            'permission' => 'crm.reports.view', 'module' => 'Crm', 'handler' => 't_crm_pipeline_report',
        ],
        'crm_metadata' => [
            'description' => 'CRM → Settings metadata: the picklists that drive the module — lead sources (with contact counts), life stages (pipeline columns in display order, with open-deal counts) and follow-up categories (with usage counts) — plus the assignable team-member list. Pass section "sources", "stages", "categories" or "users" for one list, or omit for all. Read-only; requires crm.view.',
            'parameters' => [
                'section' => ['type' => 'string', 'description' => 'sources | stages | categories | users | all (default)'],
            ],
            'permission' => 'crm.view', 'module' => 'Crm', 'handler' => 't_crm_metadata',
        ],
    ];

    // =====================================================================
    // Dashboard
    // =====================================================================

    private function t_crm_dashboard(): array
    {
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\DashboardController::class)
            ->index());
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $t = $d['totals'] ?? [];

        $pipeline = collect($d['pipeline'] ?? [])->map(fn ($s) => [
            'stage' => $s['name'], 'open deals' => (int) $s['leads'],
        ])->all();

        return [
            'summary' => 'Pipeline: ' . (int) ($t['leads'] ?? 0) . ' open lead(s) across ' . count($pipeline) . ' stage(s), '
                . (int) ($t['customers'] ?? 0) . ' customer(s), '
                . (int) ($t['converted_this_month'] ?? 0) . ' converted this month. Follow-ups: '
                . (int) ($t['followups_today'] ?? 0) . ' due today, '
                . (int) ($t['followups_overdue'] ?? 0) . ' overdue. Open proposals: '
                . (int) ($t['proposals_open'] ?? 0) . '.',
            'table' => self::tbl([$this->col('stage', 'Pipeline stage'), $this->col('open deals', 'Open deals')], $pipeline),
            'data' => [
                'open leads' => (int) ($t['leads'] ?? 0),
                'customers' => (int) ($t['customers'] ?? 0),
                'converted this month' => (int) ($t['converted_this_month'] ?? 0),
                'follow-ups due today' => (int) ($t['followups_today'] ?? 0),
                'overdue follow-ups' => (int) ($t['followups_overdue'] ?? 0),
                'open proposals' => (int) ($t['proposals_open'] ?? 0),
                'pipeline' => $pipeline,
            ],
        ];
    }

    // =====================================================================
    // Contacts
    // =====================================================================

    private function t_crm_contacts(array $a): array
    {
        [$params, $err] = $this->crmContactFilters($a);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ContactController::class)
            ->index(Request::create('/crm/api/contacts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);

        $rows = collect($page['data'] ?? [])->map(fn ($c) => $this->crmContactRow($c))->all();
        return [
            'summary' => $this->crmPageSummary('contact', $page, $rows)
                . ' Filters: type, source, stage, assigned, status, location and search all work — say which to narrow.',
            'table' => self::tbl([
                $this->col('name', 'Name'), $this->col('company', 'Company'),
                $this->col('type', 'Type'), $this->col('source', 'Source'),
                $this->col('stage', 'Stage'), $this->col('assigned', 'Assigned'),
                $this->col('phone', 'Phone'), $this->col('email', 'Email'),
                $this->col('status', 'Status'),
            ], $rows),
            'data' => $rows,
        ];
    }

    private function t_crm_contact(array $a): array
    {
        $contact = $this->crmContactResolve(trim((string) ($a['contact'] ?? '')));
        if (is_array($contact)) {
            return $contact;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ContactController::class)
            ->show($contact));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $c = $body['data'];

        $name = $this->crmContactName($c);
        $card = [
            'name' => $name,
            'company' => $c['company_name'] ?: '—',
            'type' => $this->crmContactTypeLabel($c['type'] ?? ''),
            'status' => $c['anonymized_at'] ? 'anonymized' : $this->posLabel($c['contact_status'] ?? ''),
            'email' => $c['email'] ?: '—',
            'phone' => $c['mobile'] ?: '—',
            'alternate phone' => $c['alternate_number'] ?: '—',
            'tax number' => $c['tax_number'] ?: '—',
            'source' => $c['source']['name'] ?? '—',
            'stage' => $c['life_stage']['name'] ?? '—',
            'assigned to' => $c['assignee']['name'] ?? 'unassigned',
            'location' => $c['branch']['name'] ?? 'head office',
            'address' => $this->crmAddress($c),
            'marketing opt-in' => ! empty($c['marketing_opt_in']) ? 'yes' : 'no',
            'unsubscribed' => ! empty($c['unsubscribed_at']) ? 'yes — no campaigns' : 'no',
        ];
        if (! empty($c['converted_at'])) {
            $card['converted'] = substr((string) $c['converted_at'], 0, 10)
                . (! empty($c['customer']) ? ' — linked customer ' . trim(($c['customer']['code'] ? $c['customer']['code'] . ' ' : '') . $c['customer']['name']) : '')
                . (! empty($c['supplier']) ? ' — linked supplier' : '');
        }
        if (! empty($c['portal_login'])) {
            $card['portal login'] = ($c['portal_login']['username'] ?? 'set')
                . ' (' . (! empty($c['portal_login']['is_active']) ? 'active' : 'disabled')
                . (! empty($c['portal_login']['last_login_at']) ? ', last used ' . substr((string) $c['portal_login']['last_login_at'], 0, 10) : '') . ')';
        }

        $followups = collect($c['followups'] ?? [])->take(15)->map(fn ($f) => $this->crmFollowupRow($f))->all();
        $proposals = collect($c['proposals'] ?? [])->take(10)->map(fn ($p) => $this->crmProposalRow($p))->all();
        $sales = collect($body['sales'] ?? [])->map(fn ($s) => [
            'invoice' => $s['invoice_no'],
            'date' => substr((string) $s['sale_date'], 0, 10),
            'total' => (float) $s['grand_total'],
            'balance' => (float) $s['balance_due'],
            'payment' => $this->posLabel($s['payment_status'] ?? ''),
            'state' => $this->posLabel($s['status'] ?? ''),
        ])->all();

        $out = [
            'summary' => "{$name} — {$card['type']}, {$card['status']}"
                . ($c['company_name'] ? ", {$c['company_name']}" : '')
                . ". " . count($c['followups'] ?? []) . ' follow-up(s), '
                . count($c['proposals'] ?? []) . ' proposal(s)'
                . (count($sales) ? ', ' . count($sales) . ' invoice(s) on file' : '') . '.',
            'data' => $card + [
                'recent follow-ups' => $followups,
                'proposals' => $proposals,
                'invoices' => $sales,
            ],
        ];
        if ($followups) {
            $out['table'] = self::tbl([
                $this->col('title', 'Follow-up'), $this->col('type', 'Type'),
                $this->col('starts', 'When'), $this->col('status', 'Status'),
                $this->col('category', 'Category'), $this->col('assigned', 'Assigned'),
            ], $followups);
        }
        return $out;
    }

    // =====================================================================
    // Follow-ups
    // =====================================================================

    private function t_crm_followups(array $a): array
    {
        [$params, $err] = $this->crmFollowupFilters($a);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\FollowupController::class)
            ->index(Request::create('/crm/api/followups', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);

        $rows = collect($page['data'] ?? [])->map(fn ($f) => $this->crmFollowupRow($f))->all();
        return [
            'summary' => $this->crmPageSummary('follow-up', $page, $rows)
                . ' Filter by status ("overdue" is the daily call list), type, category, contact, assignee or a date window.',
            'table' => self::tbl([
                $this->col('title', 'Title'), $this->col('contact', 'Contact'),
                $this->col('type', 'Type'), $this->col('category', 'Category'),
                $this->col('starts', 'When'), $this->col('status', 'Status'),
                $this->col('assigned', 'Assigned'), $this->col('invoice', 'Invoice'),
            ], $rows),
            'data' => $rows,
        ];
    }

    // =====================================================================
    // Proposals
    // =====================================================================

    private function t_crm_proposals(array $a): array
    {
        [$params, $err] = $this->crmProposalFilters($a);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ProposalController::class)
            ->index(Request::create('/crm/api/proposals', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);

        $rows = collect($page['data'] ?? [])->map(fn ($p) => $this->crmProposalRow($p))->all();
        return [
            'summary' => $this->crmPageSummary('proposal', $page, $rows)
                . ' Filter by state (draft, sent, accepted, declined, revised), contact or search.',
            'table' => self::tbl([
                $this->col('subject', 'Subject'), $this->col('contact', 'Contact'),
                $this->col('template', 'Template'), $this->col('status', 'Status'),
                $this->col('sent', 'Sent'), $this->col('location', 'Location'),
            ], $rows),
            'data' => $rows,
        ];
    }

    private function t_crm_proposal(array $a): array
    {
        $proposal = $this->crmProposalResolve(trim((string) ($a['proposal'] ?? '')));
        if (is_array($proposal)) {
            return $proposal;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ProposalController::class)
            ->show($proposal));
        if (is_array($res)) {
            return $res;
        }
        $p = $res->getData(true)['data'];

        $contact = $this->crmContactName($p['contact'] ?? []);
        $body = trim((string) ($p['body'] ?? ''));
        $card = [
            'subject' => $p['subject'],
            'contact' => $contact,
            'contact email' => $p['contact']['email'] ?? '—',
            'state' => $this->posLabel($p['status'] ?? ''),
            'template' => $p['template']['subject'] ?? '—',
            'created by' => $p['creator']['name'] ?? '—',
            'sent' => ! empty($p['sent_at']) ? substr((string) $p['sent_at'], 0, 10) : 'not sent yet',
            'linked proforma' => ! empty($p['proforma'])
                ? $p['proforma']['proforma_number'] . ' — ' . number_format((float) $p['proforma']['grand_total'], 2) . ' (' . $this->posLabel($p['proforma']['status'] ?? '') . ')'
                : '—',
            'attachments' => count($p['attachments'] ?? []) . ' file(s)',
            'location' => $this->crmBranchName($p['branch_id'] ?? null),
        ];
        return [
            'summary' => "{$p['subject']} — {$card['state']}, for {$contact}"
                . ($card['sent'] !== 'not sent yet' ? ", sent {$card['sent']}" : ', not sent yet') . '.',
            'data' => $card + ['body' => mb_strlen($body) > 2000 ? mb_substr($body, 0, 2000) . '… (truncated)' : $body],
        ];
    }

    // =====================================================================
    // Campaigns
    // =====================================================================

    private function t_crm_campaigns(array $a): array
    {
        $params = [];
        if (($st = $this->crmCampaignStatus($a['status'] ?? null)) !== null) {
            $params['status'] = $st;
        } elseif (trim((string) ($a['status'] ?? '')) !== '') {
            return ['summary' => "Unknown campaign state '{$a['status']}' — use draft, scheduled, sending, completed or cancelled."];
        }
        if (($ch = $this->crmCampaignChannel($a['channel'] ?? $a['type'] ?? null)) !== null) {
            $params['campaign_type'] = $ch;
        } elseif (trim((string) ($a['channel'] ?? $a['type'] ?? '')) !== '') {
            return ['summary' => "Unknown channel — campaigns go by 'email' or 'sms'."];
        }
        foreach (['search', 'page', 'per_page', 'sort', 'dir'] as $k) {
            if (isset($a[$k]) && $a[$k] !== '') {
                $params[$k] = $a[$k];
            }
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\CampaignController::class)
            ->index(Request::create('/crm/api/campaigns', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);

        $rows = collect($page['data'] ?? [])->map(fn ($c) => $this->crmCampaignRow($c))->all();
        return [
            'summary' => $this->crmPageSummary('campaign', $page, $rows),
            'table' => self::tbl([
                $this->col('name', 'Name'), $this->col('channel', 'Channel'),
                $this->col('audience', 'Audience'), $this->col('status', 'Status'),
                $this->col('recipients', 'Recipients'), $this->col('sent', 'Sent'),
                $this->col('failed', 'Failed'), $this->col('pending', 'Pending'),
            ], $rows),
            'data' => $rows,
        ];
    }

    private function t_crm_campaign(array $a): array
    {
        $campaign = $this->crmCampaignResolve(trim((string) ($a['campaign'] ?? '')));
        if (is_array($campaign)) {
            return $campaign;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\CampaignController::class)
            ->show($campaign));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $c = $body['data'];

        $analytics = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\CampaignController::class)
            ->analytics($campaign));
        $stats = is_array($analytics) ? [] : ($analytics->getData(true)['data'] ?? []);

        $logs = collect($body['logs'] ?? [])->take(40)->map(fn ($l) => [
            'contact' => $this->crmContactName($l['contact'] ?? []),
            'status' => $this->posLabel($l['delivery_status'] ?? ''),
            'sent' => ! empty($l['sent_at']) ? substr((string) $l['sent_at'], 0, 16) : '—',
            'note' => $l['error_message'] ?: '—',
        ])->all();

        $card = $this->crmCampaignRow($c) + [
            'subject' => $c['subject'] ?: '—',
            'scheduled for' => ! empty($c['scheduled_at']) ? substr((string) $c['scheduled_at'], 0, 16) : '—',
            'created by' => $c['creator']['name'] ?? '—',
            'delivery' => 'total ' . (int) ($stats['total'] ?? 0)
                . ' — sent ' . (int) ($stats['sent'] ?? 0)
                . ', failed ' . (int) ($stats['failed'] ?? 0)
                . ', bounced ' . (int) ($stats['bounced'] ?? 0)
                . ', pending ' . (int) ($stats['pending'] ?? 0),
        ];

        $out = [
            'summary' => "{$c['name']} — {$card['status']} {$card['channel']} campaign to {$card['audience']}: "
                . ($card['delivery'] ?? '') . '.',
            'data' => $card + ['recent deliveries' => $logs],
        ];
        if ($logs) {
            $out['table'] = self::tbl([
                $this->col('contact', 'Contact'), $this->col('status', 'Status'),
                $this->col('sent', 'Sent'), $this->col('note', 'Note'),
            ], $logs);
        }
        return $out;
    }

    // =====================================================================
    // Reports
    // =====================================================================

    private function t_crm_followup_matrix(array $a): array
    {
        [$params, $err] = $this->crmReportParams($a);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ReportController::class)
            ->followupMatrix(Request::create('/crm/api/reports/followup-matrix', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? [])->map(fn ($r) => [
            'user' => $r['user_name'] ?? $r['name'] ?? '—',
            'total' => (int) ($r['total_followups'] ?? 0),
            'completed' => (int) ($r['completed_count'] ?? 0),
            'overdue' => (int) ($r['overdue_count'] ?? 0),
            'scheduled' => (int) ($r['scheduled_count'] ?? 0),
            'cancelled' => (int) ($r['cancelled_count'] ?? 0),
        ])->all();
        $range = $body['range'] ?? [];
        return [
            'summary' => 'Follow-up matrix ' . ($range['start'] ?? '?') . ' → ' . ($range['end'] ?? '?')
                . ': ' . count($rows) . ' team member(s) with activity'
                . ($rows ? ' — most active: ' . $rows[0]['user'] . ' (' . $rows[0]['total'] . ')' : '') . '.',
            'table' => self::tbl([
                $this->col('user', 'Team member'), $this->col('total', 'Total'),
                $this->col('completed', 'Completed'), $this->col('overdue', 'Overdue'),
                $this->col('scheduled', 'Scheduled'), $this->col('cancelled', 'Cancelled'),
            ], $rows),
            'data' => $rows,
        ];
    }

    private function t_crm_conversion_report(array $a): array
    {
        [$params, $err] = $this->crmReportParams($a);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ReportController::class)
            ->conversionBySource(Request::create('/crm/api/reports/conversion-by-source', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? [])->map(fn ($r) => [
            'source' => $r['source_name'],
            'contacts' => (int) $r['total_contacts'],
            'converted' => (int) $r['converted_count'],
            'conversion rate' => number_format((float) $r['conversion_rate'], 1) . '%',
        ])->all();
        $best = collect($rows)->sortByDesc('converted')->first();
        return [
            'summary' => 'Conversion by lead source: ' . count($rows) . ' source(s)'
                . ($best && $best['converted'] > 0 ? " — best producer: {$best['source']} ({$best['converted']} converted, {$best['conversion rate']})" : '')
                . '.',
            'table' => self::tbl([
                $this->col('source', 'Source'), $this->col('contacts', 'Contacts'),
                $this->col('converted', 'Converted'), $this->col('conversion rate', 'Conversion rate'),
            ], $rows),
            'data' => $rows,
        ];
    }

    private function t_crm_pipeline_report(array $a): array
    {
        [$params, $err] = $this->crmReportParams($a);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ReportController::class)
            ->pipeline(Request::create('/crm/api/reports/pipeline', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? [])->map(fn ($r) => [
            'stage' => $r['stage_name'], 'open deals' => (int) $r['total_deals'],
        ])->all();
        $total = collect($rows)->sum('open deals');
        return [
            'summary' => "Pipeline funnel: {$total} open deal(s) across " . count($rows) . ' stage(s).',
            'table' => self::tbl([$this->col('stage', 'Pipeline stage'), $this->col('open deals', 'Open deals')], $rows),
            'data' => $rows,
        ];
    }

    // =====================================================================
    // Metadata lists
    // =====================================================================

    private function t_crm_metadata(array $a): array
    {
        $section = strtolower(trim((string) ($a['section'] ?? 'all')));
        if (! in_array($section, ['all', 'sources', 'stages', 'categories', 'users'], true)) {
            return ['summary' => "Unknown section '{$section}' — use sources, stages, categories, users or all."];
        }
        $out = ['data' => []];
        $bits = [];

        if (in_array($section, ['all', 'sources'], true)) {
            $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\SourceController::class)->index());
            if (is_array($res)) {
                return $res;
            }
            $sources = collect($res->getData(true)['data'] ?? [])->map(fn ($s) => [
                'source' => $s['name'], 'contacts' => (int) ($s['contacts_count'] ?? 0),
                'description' => $s['description'] ?: '—',
            ])->all();
            $out['data']['lead sources'] = $sources;
            $bits[] = count($sources) . ' lead source(s)';
        }
        if (in_array($section, ['all', 'stages'], true)) {
            $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\LifeStageController::class)->index());
            if (is_array($res)) {
                return $res;
            }
            $stages = collect($res->getData(true)['data'] ?? [])->map(fn ($s) => [
                'stage' => $s['name'], 'order' => (int) ($s['display_order'] ?? 0),
                'open deals' => (int) ($s['contacts_count'] ?? 0),
            ])->all();
            $out['data']['pipeline stages'] = $stages;
            $bits[] = count($stages) . ' pipeline stage(s)';
        }
        if (in_array($section, ['all', 'categories'], true)) {
            $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\FollowupCategoryController::class)->index());
            if (is_array($res)) {
                return $res;
            }
            $cats = collect($res->getData(true)['data'] ?? [])->map(fn ($s) => [
                'category' => $s['name'], 'follow-ups' => (int) ($s['followups_count'] ?? 0),
            ])->all();
            $out['data']['follow-up categories'] = $cats;
            $bits[] = count($cats) . ' follow-up categor' . (count($cats) === 1 ? 'y' : 'ies');
        }
        if (in_array($section, ['all', 'users'], true)) {
            // Same assignable-user set the contact form offers — company
            // members via company membership or a branch of this company.
            $cid = (int) session('current_company_id');
            $users = \App\Models\User::query()
                ->where(function ($q) use ($cid) {
                    $q->whereHas('companies', fn ($cq) => $cq->where('companies.id', $cid))
                        ->orWhereHas('branches', fn ($bq) => $bq->whereHas('company', fn ($cq) => $cq->where('companies.id', $cid)));
                })
                ->orderBy('name')->limit(200)->get()
                ->map(fn ($u) => ['name' => $u->name])->all();
            $out['data']['team members'] = $users;
            $bits[] = count($users) . ' team member(s)';
        }

        $out['summary'] = 'CRM picklists: ' . implode(', ', $bits) . '.';
        if (count($out['data']) === 1) {
            $rows = array_values($out['data'])[0];
            $first = array_key_first($rows[0] ?? ['x' => '']);
            // Second column = the count column for the table view.
            $keys = array_keys($rows[0] ?? []);
            $second = collect($keys)->first(fn ($k) => in_array($k, ['contacts', 'open deals', 'follow-ups'], true))
                ?? ($keys[1] ?? 'count');
            $out['table'] = self::tbl([$this->col($first, ucfirst($first)), $this->col($second, ucfirst($second))], $rows);
        }
        return $out;
    }

    // =====================================================================
    // Filter building + resolution
    // =====================================================================

    private function crmContactFilters(array $a): array
    {
        $params = [];
        if (($t = $this->crmContactType($a['type'] ?? null)) !== null) {
            $params['type'] = $t;
        } elseif (trim((string) ($a['type'] ?? '')) !== '') {
            return [null, ['summary' => "Unknown contact type '{$a['type']}' — use lead, customer, supplier or both."]];
        }
        if (($s = $this->crmStatus($a['status'] ?? null, ['active', 'inactive', 'converted'])) !== null) {
            $params['contact_status'] = $s;
        } elseif (trim((string) ($a['status'] ?? '')) !== '') {
            return [null, ['summary' => "Unknown contact status '{$a['status']}' — use active, inactive or converted."]];
        }
        foreach ([['source', 'crmSourceResolve', 'source_id', 'lead source'], ['stage', 'crmStageResolve', 'life_stage_id', 'pipeline stage']] as [$arg, $fn, $key, $label]) {
            $ref = trim((string) ($a[$arg] ?? ''));
            if ($ref === '') {
                continue;
            }
            $id = $this->{$fn}($ref);
            if (is_array($id)) {
                return [null, $id];
            }
            $params[$key] = $id;
        }
        $ref = trim((string) ($a['assigned'] ?? ''));
        if ($ref !== '') {
            $id = $this->crmUserResolve($ref);
            if (is_array($id)) {
                return [null, $id];
            }
            $params['assigned_to'] = $id;
        }
        if (($err = $this->crmBranchParam($a, $params)) !== null) {
            return [null, $err];
        }
        foreach (['search', 'page', 'per_page'] as $k) {
            if (isset($a[$k]) && $a[$k] !== '') {
                $params[$k] = $a[$k];
            }
        }
        if (($sort = $this->crmSort($a['sort'] ?? null, [
            'name' => 'name', 'company' => 'company_name', 'type' => 'type', 'source' => 'source',
            'stage' => 'life_stage', 'assigned' => 'assigned_to', 'mobile' => 'mobile', 'email' => 'email',
        ], $params)) !== null) {
            $params += $sort;
        }
        return [$params, null];
    }

    private function crmFollowupFilters(array $a): array
    {
        $params = [];
        if (($s = $this->crmStatus($a['status'] ?? null, ['scheduled', 'completed', 'cancelled', 'overdue'])) !== null) {
            $params['status'] = $s;
        } elseif (trim((string) ($a['status'] ?? '')) !== '') {
            return [null, ['summary' => "Unknown follow-up status '{$a['status']}' — use scheduled, completed, cancelled or overdue."]];
        }
        if (($t = $this->crmFollowupType($a['type'] ?? null)) !== null) {
            $params['type'] = $t;
        } elseif (trim((string) ($a['type'] ?? '')) !== '') {
            return [null, ['summary' => "Unknown follow-up type '{$a['type']}' — use lead, customer or invoice."]];
        }
        $ref = trim((string) ($a['contact'] ?? ''));
        if ($ref !== '') {
            $c = $this->crmContactResolve($ref);
            if (is_array($c)) {
                return [null, $c];
            }
            $params['contact_id'] = $c->id;
        }
        $ref = trim((string) ($a['assigned'] ?? ''));
        if ($ref !== '') {
            $id = $this->crmUserResolve($ref);
            if (is_array($id)) {
                return [null, $id];
            }
            $params['assigned_to'] = $id;
        }
        $ref = trim((string) ($a['category'] ?? ''));
        if ($ref !== '') {
            $id = $this->crmCategoryResolve($ref);
            if (is_array($id)) {
                return [null, $id];
            }
            $params['category_id'] = $id;
        }
        if (($err = $this->crmBranchParam($a, $params)) !== null) {
            return [null, $err];
        }
        if (trim((string) ($a['from'] ?? '')) !== '') {
            $params['start_date'] = trim((string) $a['from']);
        }
        if (trim((string) ($a['to'] ?? '')) !== '') {
            $params['end_date'] = trim((string) $a['to']);
        }
        foreach (['search', 'page', 'per_page'] as $k) {
            if (isset($a[$k]) && $a[$k] !== '') {
                $params[$k] = $a[$k];
            }
        }
        if (($sort = $this->crmSort($a['sort'] ?? null, [
            'title' => 'title', 'contact' => 'contact', 'type' => 'type', 'category' => 'category',
            'start' => 'start_datetime', 'end' => 'end_datetime', 'invoice' => 'sale',
            'assignee' => 'assignee', 'status' => 'status',
        ], $params)) !== null) {
            $params += $sort;
        }
        return [$params, null];
    }

    private function crmProposalFilters(array $a): array
    {
        $params = [];
        if (($s = $this->crmStatus($a['status'] ?? null, ['draft', 'sent', 'accepted', 'declined', 'revised'])) !== null) {
            $params['status'] = $s;
        } elseif (trim((string) ($a['status'] ?? '')) !== '') {
            return [null, ['summary' => "Unknown proposal state '{$a['status']}' — use draft, sent, accepted, declined or revised."]];
        }
        $ref = trim((string) ($a['contact'] ?? ''));
        if ($ref !== '') {
            $c = $this->crmContactResolve($ref);
            if (is_array($c)) {
                return [null, $c];
            }
            $params['contact_id'] = $c->id;
        }
        if (($err = $this->crmBranchParam($a, $params)) !== null) {
            return [null, $err];
        }
        foreach (['search', 'page', 'per_page'] as $k) {
            if (isset($a[$k]) && $a[$k] !== '') {
                $params[$k] = $a[$k];
            }
        }
        return [$params, null];
    }

    /** Report params — branch filter goes through constrain() so 0 = head office works. */
    private function crmReportParams(array $a): array
    {
        $params = [];
        if (trim((string) ($a['from'] ?? '')) !== '') {
            $params['start_date'] = trim((string) $a['from']);
        }
        if (trim((string) ($a['to'] ?? '')) !== '') {
            $params['end_date'] = trim((string) $a['to']);
        }
        $ref = trim((string) ($a['location'] ?? ''));
        if ($ref !== '') {
            $loc = $this->resolveTransferLocation($ref);
            if (is_array($loc)) {
                return [null, ['summary' => str_replace('{side}', 'location', $loc['summary'])]];
            }
            $params['branch_id'] = $loc; // 0 honoured as company-level by constrain()
        }
        return [$params, null];
    }

    /** branch_id for index endpoints — only real branches are filterable (the page's own limit). */
    private function crmBranchParam(array $a, array &$params): ?array
    {
        $ref = trim((string) ($a['location'] ?? ''));
        if ($ref === '') {
            return null;
        }
        $loc = $this->resolveTransferLocation($ref);
        if (is_array($loc)) {
            return ['summary' => str_replace('{side}', 'location', $loc['summary'])];
        }
        if ($loc === 0) {
            return null; // "head office" isn't filterable on these lists — all locations show
        }
        $params['branch_id'] = $loc;
        return null;
    }

    /** English sort word → ?sort=&dir= params. "-name" flips direction. */
    private function crmSort(mixed $word, array $map, array $params): ?array
    {
        $w = strtolower(trim((string) ($word ?? '')));
        if ($w === '') {
            return null;
        }
        $dir = 'asc';
        if (str_starts_with($w, '-')) {
            $dir = 'desc';
            $w = substr($w, 1);
        } elseif (str_ends_with($w, ' desc')) {
            $dir = 'desc';
            $w = trim(substr($w, 0, -5));
        }
        if (! isset($map[$w])) {
            return null;
        }
        return ['sort' => $map[$w], 'dir' => $dir];
    }

    // =====================================================================
    // Vocabulary maps — English in, codes out to the endpoint
    // =====================================================================

    private function crmContactType(mixed $v): ?string
    {
        return match (strtolower(trim((string) ($v ?? '')))) {
            'lead', 'leads' => 'lead',
            'customer', 'customers' => 'customer',
            'supplier', 'suppliers' => 'supplier',
            'both', 'customer and supplier', 'customer & supplier' => 'both',
            default => null,
        };
    }

    private function crmStatus(mixed $v, array $allowed): ?string
    {
        $w = strtolower(trim((string) ($v ?? '')));
        return in_array($w, $allowed, true) ? $w : null;
    }

    private function crmFollowupType(mixed $v): ?string
    {
        $w = strtolower(trim((string) ($v ?? '')));
        return match (true) {
            str_starts_with($w, 'lead') => 'lead_followup',
            str_starts_with($w, 'customer') => 'customer_followup',
            str_starts_with($w, 'invoice'), str_starts_with($w, 'bill') => 'invoice_followup',
            default => null,
        };
    }

    private function crmCampaignStatus(mixed $v): ?string
    {
        return match (strtolower(trim((string) ($v ?? '')))) {
            'sending', 'processing', 'in progress', 'running' => 'processing',
            default => $this->crmStatus($v, ['draft', 'scheduled', 'processing', 'completed', 'cancelled']),
        };
    }

    private function crmCampaignChannel(mixed $v): ?string
    {
        return match (strtolower(trim((string) ($v ?? '')))) {
            'email', 'mail', 'e-mail' => 'email',
            'sms', 'text', 'texts' => 'sms',
            default => null,
        };
    }

    private function crmContactTypeLabel(string $type): string
    {
        return match ($type) {
            'both' => 'customer & supplier',
            default => $this->posLabel($type ?: 'contact'),
        };
    }

    private function crmFollowupTypeLabel(string $type): string
    {
        return match ($type) {
            'lead_followup' => 'lead follow-up',
            'customer_followup' => 'customer follow-up',
            'invoice_followup' => 'invoice follow-up',
            default => $this->posLabel($type),
        };
    }

    private function crmAudienceLabel(?string $targetType): string
    {
        return match ($targetType) {
            'all_leads' => 'all leads',
            'all_customers' => 'all customers',
            'source_wise' => 'selected lead sources',
            'life_stage_wise' => 'selected pipeline stages',
            'custom_group' => 'a hand-picked group',
            default => $this->posLabel($targetType ?: ''),
        };
    }

    // =====================================================================
    // Resolution — same visibility tier as the page (assigned/created-only
    // without crm.view_all)
    // =====================================================================

    private function crmVisibleContacts()
    {
        $q = CrmContact::query();
        $user = \Illuminate\Support\Facades\Auth::user();
        if (! $user?->hasPermission('crm.view_all')) {
            $q->where(fn ($w) => $w->where('assigned_to', $user?->id ?? 0)->orWhere('created_by', $user?->id ?? 0));
        }
        return $q;
    }

    private function crmContactResolve(string $ref): CrmContact|array
    {
        if ($ref === '') {
            return ['summary' => 'Which contact? Give me a name, company, email or phone.'];
        }
        $found = $this->crmVisibleContacts()
            ->where(function ($q) use ($ref) {
                $q->where('first_name', 'like', "%{$ref}%")->orWhere('last_name', 'like', "%{$ref}%")
                    ->orWhere('company_name', 'like', "%{$ref}%")->orWhere('email', 'like', "%{$ref}%")
                    ->orWhere('mobile', 'like', "%{$ref}%");
            })
            ->orderBy('id')->limit(8)->get();
        if ($found->isEmpty() && ctype_digit($ref)) {
            $byId = $this->crmVisibleContacts()->where('id', (int) $ref)->first();
            $found = $byId ? collect([$byId]) : $found;
        }
        return match (true) {
            $found->isEmpty() => ['summary' => "No contact matching '{$ref}' in your visible list — crm_contacts searches the directory."],
            $found->count() === 1 => $found->first(),
            default => ['summary' => "Several contacts match '{$ref}': "
                . $found->map(fn ($c) => $this->crmContactName($c->toArray()) . ($c->company_name ? " ({$c->company_name})" : ''))->implode(', ') . ' — which one?'],
        };
    }

    private function crmProposalResolve(string $ref): CrmProposal|array
    {
        if ($ref === '') {
            return ['summary' => 'Which proposal? Give me subject words or the contact name.'];
        }
        $user = \Illuminate\Support\Facades\Auth::user();
        $found = CrmProposal::query()
            ->leftJoin('crm_leads_and_customers as contacts', 'crm_proposals.contact_id', '=', 'contacts.id')
            ->select('crm_proposals.*')
            ->where(function ($q) use ($ref) {
                $q->where('crm_proposals.subject', 'like', "%{$ref}%")
                    ->orWhere('contacts.first_name', 'like', "%{$ref}%")
                    ->orWhere('contacts.last_name', 'like', "%{$ref}%")
                    ->orWhere('contacts.company_name', 'like', "%{$ref}%");
            })
            ->when(! $user?->hasPermission('crm.view_all'), fn ($q) =>
                $q->where(fn ($w) => $w->where('crm_proposals.created_by', $user?->id ?? 0)
                    ->orWhere('contacts.assigned_to', $user?->id ?? 0)
                    ->orWhere('contacts.created_by', $user?->id ?? 0)))
            ->orderByDesc('crm_proposals.id')->limit(8)->get();
        return match (true) {
            $found->isEmpty() => ['summary' => "No proposal matching '{$ref}' — crm_proposals lists them."],
            $found->count() === 1 => $found->first(),
            default => ['summary' => "Several proposals match '{$ref}': "
                . $found->map(fn ($p) => $p->subject)->implode(', ') . ' — which one?'],
        };
    }

    private function crmCampaignResolve(string $ref): CrmCampaign|array
    {
        if ($ref === '') {
            return ['summary' => 'Which campaign? Give me its name.'];
        }
        $found = CrmCampaign::query()->where('name', 'like', "%{$ref}%")->orderByDesc('id')->limit(8)->get();
        return match (true) {
            $found->isEmpty() => ['summary' => "No campaign matching '{$ref}' — crm_campaigns lists them."],
            $found->count() === 1 => $found->first(),
            default => ['summary' => "Several campaigns match '{$ref}': "
                . $found->map(fn ($c) => $c->name)->implode(', ') . ' — which one?'],
        };
    }

    private function crmSourceResolve(string $ref): int|array
    {
        return $this->crmLookupResolve(CrmSource::query(), $ref, 'lead source');
    }

    private function crmStageResolve(string $ref): int|array
    {
        return $this->crmLookupResolve(CrmLifeStage::query(), $ref, 'pipeline stage');
    }

    private function crmCategoryResolve(string $ref): int|array
    {
        return $this->crmLookupResolve(CrmFollowupCategory::query(), $ref, 'follow-up category');
    }

    private function crmLookupResolve($query, string $ref, string $label): int|array
    {
        $found = (clone $query)->where('name', 'like', "%{$ref}%")->orderBy('name')->limit(8)->get();
        return match (true) {
            $found->isEmpty() => ['summary' => "No {$label} matching '{$ref}' — crm_metadata lists them."],
            $found->count() === 1 => (int) $found->first()->id,
            default => ['summary' => "Several {$label}s match '{$ref}': "
                . $found->pluck('name')->implode(', ') . ' — which one?'],
        };
    }

    /** Assignable user by name — same set the contact form offers. */
    private function crmUserResolve(string $ref): int|array
    {
        $cid = (int) session('current_company_id');
        $found = \App\Models\User::query()
            ->where(function ($q) use ($cid) {
                $q->whereHas('companies', fn ($cq) => $cq->where('companies.id', $cid))
                    ->orWhereHas('branches', fn ($bq) => $bq->whereHas('company', fn ($cq) => $cq->where('companies.id', $cid)));
            })
            ->where('name', 'like', "%{$ref}%")
            ->orderBy('name')->limit(8)->get();
        return match (true) {
            $found->isEmpty() => ['summary' => "No team member matching '{$ref}'."],
            $found->count() === 1 => (int) $found->first()->id,
            default => ['summary' => "Several team members match '{$ref}': "
                . $found->pluck('name')->implode(', ') . ' — which one?'],
        };
    }

    // =====================================================================
    // Row presentation — English keys only
    // =====================================================================

    private function crmBranchName(?int $id): string
    {
        if (! $id) {
            return 'head office';
        }
        static $names = [];
        return $names[$id] ??= \App\Models\Branch::find($id)?->name ?? '—';
    }

    private function crmContactName(array $c): string
    {
        $name = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''));
        return $name !== '' ? $name : ($c['company_name'] ?? $c['display_name'] ?? '—');
    }

    private function crmAddress(array $c): string
    {
        $parts = array_filter([$c['address_line_1'] ?? null, $c['address_line_2'] ?? null,
            $c['city'] ?? null, $c['state'] ?? null, $c['country'] ?? null, $c['zip_code'] ?? null]);
        return $parts ? implode(', ', $parts) : '—';
    }

    private function crmContactRow(array $c): array
    {
        return [
            'name' => $this->crmContactName($c),
            'company' => $c['company_name'] ?: '—',
            'type' => $this->crmContactTypeLabel($c['type'] ?? ''),
            'source' => $c['source']['name'] ?? '—',
            'stage' => $c['life_stage']['name'] ?? '—',
            'assigned' => $c['assignee']['name'] ?? 'unassigned',
            'phone' => $c['mobile'] ?: '—',
            'email' => $c['email'] ?: '—',
            'status' => ! empty($c['anonymized_at']) ? 'anonymized' : $this->posLabel($c['contact_status'] ?? ''),
        ];
    }

    private function crmFollowupRow(array $f): array
    {
        $row = [
            'title' => $f['title'] ?? '—',
            'contact' => $this->crmContactName($f['contact'] ?? []),
            'type' => $this->crmFollowupTypeLabel($f['type'] ?? ''),
            'category' => $f['category']['name'] ?? '—',
            'starts' => ! empty($f['start_datetime']) ? substr((string) $f['start_datetime'], 0, 16) : '—',
            'status' => $this->posLabel($f['status'] ?? ''),
            'assigned' => $f['assignee']['name'] ?? '—',
            'invoice' => $f['sale']['invoice_no'] ?? '—',
        ];
        if (! empty($f['is_recurring'])) {
            $row['recurs'] = 'every ' . (int) ($f['recurrence_interval'] ?? 1) . ' ' . $this->posLabel($f['recurrence_type'] ?? '');
        }
        return $row;
    }

    private function crmProposalRow(array $p): array
    {
        return [
            'subject' => $p['subject'] ?? '—',
            'contact' => $this->crmContactName($p['contact'] ?? [])
                ?: ($p['contact_display_name'] ?? '—'),
            'template' => $p['template']['subject'] ?? '—',
            'status' => $this->posLabel($p['status'] ?? ''),
            'sent' => ! empty($p['sent_at']) ? substr((string) $p['sent_at'], 0, 10) : 'not sent',
            'location' => $this->crmBranchName($p['branch_id'] ?? null),
        ];
    }

    private function crmCampaignRow(array $c): array
    {
        return [
            'name' => $c['name'] ?? '—',
            'channel' => ($c['campaign_type'] ?? '') === 'sms' ? 'SMS' : 'email',
            'audience' => $this->crmAudienceLabel($c['target_type'] ?? null),
            'status' => $this->posLabel($c['status'] ?? ''),
            'recipients' => (int) ($c['total_recipients'] ?? 0),
            'sent' => (int) ($c['sent_count'] ?? 0),
            'failed' => (int) ($c['failed_count'] ?? 0),
            'pending' => (int) ($c['pending_count'] ?? 0),
            'scheduled for' => ! empty($c['scheduled_at']) ? substr((string) $c['scheduled_at'], 0, 16) : '—',
        ];
    }

    private function crmPageSummary(string $noun, array $page, array $rows): string
    {
        $total = (int) ($page['total'] ?? count($rows));
        if ($total === 0) {
            return "No {$noun}s match.";
        }
        return 'Showing ' . count($rows) . " of {$total} {$noun}(s)"
            . (($page['last_page'] ?? 1) > 1 ? " — page {$page['current_page']} of {$page['last_page']}" : '') . '.';
    }
}
