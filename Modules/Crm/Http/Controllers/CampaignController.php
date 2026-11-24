<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Models\HRMbot\AuditLog;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Crm\Models\CrmCampaign;
use Modules\Crm\Models\CrmCampaignLog;
use Modules\Crm\Services\CampaignDispatchService;
use App\Support\Idempotent;
use App\Support\TableParams;

class CampaignController extends Controller
{
    use ExportsTable;
    use SortsTable;

    protected function indexExportColumns(): array
    {
        return [
            ['key' => 'name', 'label' => __('Name')],
            ['key' => 'campaign_type', 'label' => __('Type')],
            ['key' => 'target_type', 'label' => __('Audience')],
            ['key' => 'total_recipients', 'label' => __('Recipients')],
            ['key' => 'sent_count', 'label' => __('Sent')],
            ['key' => 'failed_count', 'label' => __('Failed')],
            ['key' => 'pending_count', 'label' => __('Pending')],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'scheduled_at', 'label' => __('Scheduled'), 'format' => 'datetime'],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = CrmCampaign::query()->with('creator:id,name')
            ->withCount([
                'logs as total_recipients',
                'logs as sent_count' => fn ($q) => $q->where('delivery_status', 'sent'),
                'logs as failed_count' => fn ($q) => $q->whereIn('delivery_status', ['failed', 'bounced']),
                'logs as pending_count' => fn ($q) => $q->where('delivery_status', 'pending'),
            ]);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('campaign_type')) {
            $query->where('campaign_type', $request->campaign_type);
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%")
                    ->orWhere('message_body', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'name' => 'crm_campaigns.name',
            'campaign_type' => 'crm_campaigns.campaign_type',
            'target_type' => 'crm_campaigns.target_type',
            'total_recipients' => 'total_recipients',
            'sent_count' => 'sent_count',
            'failed_count' => 'failed_count',
            'pending_count' => 'pending_count',
            'status' => 'crm_campaigns.status',
            'scheduled_at' => 'crm_campaigns.scheduled_at',
        ], 'crm_campaigns.created_at', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->indexExportColumns(), 'crm-campaigns', 'CRM Campaigns')) {
            return $resp;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
    }

    /**
     * Campaigns have no branch — the audience resolves company-wide, so a
     * blast from a branch-restricted account would mail contacts at
     * branches the sender can't even see. Writes require unrestricted
     * (company-level) access; reads stay open on crm.view.
     */
    private function assertCompanyWide(): void
    {
        BranchScope::assertCanViewCompanyLevel();
    }

    public function store(Request $request, CampaignDispatchService $dispatch): JsonResponse
    {
        $this->assertCompanyWide();

        // Replayed submission — the original request created (and possibly
        // launched) the campaign; replaying must not re-enqueue recipients.
        if ($existing = Idempotent::existing(CrmCampaign::class, $request)) {
            return response()->json([
                'message' => __('Campaign already created.'),
                'data' => $existing->fresh(),
                'replayed' => true,
            ], 200);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'name' => ['required', 'string', 'max:255'],
            'campaign_type' => ['required', Rule::in(['email', 'sms'])],
            'target_type' => ['required', Rule::in(['all_leads', 'all_customers', 'source_wise', 'life_stage_wise', 'custom_group'])],
            'target_filter' => ['nullable', 'array', 'max:10'],
            // Bounded to whitelist — unknown filter keys are dropped.
            'target_filter.source_ids' => ['nullable', 'array', 'max:200'],
            'target_filter.source_ids.*' => ['integer', 'min:1'],
            'target_filter.life_stage_ids' => ['nullable', 'array', 'max:200'],
            'target_filter.life_stage_ids.*' => ['integer', 'min:1'],
            'target_filter.contact_ids' => ['nullable', 'array', 'max:5000'],
            'target_filter.contact_ids.*' => ['integer', 'min:1'],
            'subject' => ['nullable', 'string', 'max:255', 'required_if:campaign_type,email'],
            // ~31 SMS segments — beyond that a blast becomes real money.
            'message_body' => ['required', 'string', 'max:5000'],
            'scheduled_at' => ['nullable', 'date'],
            'launch' => ['nullable', 'boolean'],
        ]);

        $campaign = Idempotent::run($request, CrmCampaign::class, fn () => DB::transaction(function () use ($validated, $dispatch, $request) {
            $campaign = CrmCampaign::create([
                ...$validated,
                ...Idempotent::attribute($request),
                'created_by' => Auth::id(),
                'status' => ! empty($validated['launch'])
                    ? (! empty($validated['scheduled_at']) ? 'scheduled' : 'processing')
                    : 'draft',
            ]);

            if (! empty($validated['launch'])) {
                $dispatch->enqueue($campaign);
            }

            if ($campaign->wasRecentlyCreated) {
                $this->logAudit('created', $campaign);
            }

            return $campaign;
        }));

        return response()->json([
            'message' => __('Campaign created.'),
            'data' => $campaign->fresh(),
        ], 201);
    }

    public function show(CrmCampaign $campaign): JsonResponse
    {
        return response()->json([
            'data' => $campaign->load('creator:id,name'),
            'logs' => $campaign->logs()->with('contact:id,first_name,last_name,company_name')->latest()->limit(200)->get(),
        ]);
    }

    public function update(Request $request, CrmCampaign $campaign): JsonResponse
    {
        $this->assertCompanyWide();

        if (! in_array($campaign->status, ['draft', 'scheduled'])) {
            return response()->json(['message' => __('Only draft or scheduled campaigns can be edited.')], 422);
        }

        $oldValues = $campaign->getAttributes();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'campaign_type' => ['sometimes', Rule::in(['email', 'sms'])],
            'target_type' => ['sometimes', Rule::in(['all_leads', 'all_customers', 'source_wise', 'life_stage_wise', 'custom_group'])],
            'target_filter' => ['nullable', 'array', 'max:10'],
            'target_filter.source_ids' => ['nullable', 'array', 'max:200'],
            'target_filter.source_ids.*' => ['integer', 'min:1'],
            'target_filter.life_stage_ids' => ['nullable', 'array', 'max:200'],
            'target_filter.life_stage_ids.*' => ['integer', 'min:1'],
            'target_filter.contact_ids' => ['nullable', 'array', 'max:5000'],
            'target_filter.contact_ids.*' => ['integer', 'min:1'],
            'subject' => ['nullable', 'string', 'max:255'],
            'message_body' => ['sometimes', 'string', 'max:5000'],
            'scheduled_at' => ['nullable', 'date'],
        ]);

        DB::transaction(function () use ($campaign, $validated, $oldValues) {
            $campaign->update($validated);

            // Editing a queued blast silently changes what thousands of
            // recipients receive — record who changed what.
            $this->logAudit('updated', $campaign, $oldValues);
        });

        return response()->json(['message' => __('Campaign updated.'), 'data' => $campaign->fresh()]);
    }

    /**
     * Pull a scheduled campaign back to draft and discard its pending
     * recipient queue — a relaunch re-resolves the audience fresh.
     */
    public function cancel(CrmCampaign $campaign): JsonResponse
    {
        $this->assertCompanyWide();

        if ($campaign->status !== 'scheduled') {
            return response()->json(['message' => __('Only scheduled campaigns can be cancelled.')], 422);
        }

        DB::transaction(function () use ($campaign) {
            $campaign->logs()->where('delivery_status', 'pending')->delete();
            $campaign->update(['status' => 'draft', 'scheduled_at' => null]);
            $this->logAudit('cancelled', $campaign);
        });

        return response()->json(['message' => __('Campaign cancelled and returned to draft.'), 'data' => $campaign->fresh()]);
    }

    public function destroy(CrmCampaign $campaign): JsonResponse
    {
        $this->assertCompanyWide();

        // Launched campaigns and their crm_campaign_logs are the delivery
        // record — the only deletable state is a draft. Scheduled campaigns
        // must be cancelled back to draft first.
        if ($campaign->status !== 'draft') {
            return response()->json(['message' => __('Only draft campaigns can be deleted — cancel a scheduled campaign first; sent campaigns are kept as the delivery record.')], 422);
        }

        DB::transaction(function () use ($campaign) {
            $this->logAudit('deleted', $campaign);
            $campaign->delete();
        });

        return response()->json(['message' => __('Campaign deleted.')]);
    }

    /**
     * Launch a draft/scheduled campaign — enqueues recipients; the
     * scheduled command drains the queue in batches.
     */
    public function launch(CrmCampaign $campaign, CampaignDispatchService $dispatch): JsonResponse
    {
        $this->assertCompanyWide();

        if (! in_array($campaign->status, ['draft', 'scheduled'])) {
            return response()->json(['message' => __('Campaign already launched.')], 422);
        }

        $count = DB::transaction(function () use ($campaign, $dispatch) {
            $campaign->update(['status' => 'processing']);
            $count = $dispatch->enqueue($campaign);
            $this->logAudit('launched', $campaign);

            return $count;
        });

        return response()->json(['message' => __('Campaign launched — :count recipient(s) enqueued.', ['count' => $count]), 'data' => $campaign->fresh()]);
    }

    public function analytics(CrmCampaign $campaign): JsonResponse
    {
        $stats = $campaign->logs()
            ->select('delivery_status', DB::raw('COUNT(*) as count'))
            ->groupBy('delivery_status')
            ->pluck('count', 'delivery_status');

        return response()->json([
            'data' => [
                'campaign' => $campaign,
                'total' => $campaign->logs()->count(),
                'pending' => (int) ($stats['pending'] ?? 0),
                'sent' => (int) ($stats['sent'] ?? 0),
                'failed' => (int) ($stats['failed'] ?? 0),
                'bounced' => (int) ($stats['bounced'] ?? 0),
            ],
        ]);
    }

    private function logAudit(string $action, CrmCampaign $campaign, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $campaign->company_id ?? session('current_company_id'),
            'branch_id' => null, // campaigns are company-level subjects
            'user_id' => Auth::id(),
            'module' => 'crm_campaign',
            'action' => $action,
            'subject_type' => 'CrmCampaign',
            'subject_id' => $campaign->id,
            'subject_name' => $campaign->name,
            'description' => "CRM campaign {$campaign->name} {$action}",
            'old_values' => $oldValues,
            'new_values' => $campaign->fresh()->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
