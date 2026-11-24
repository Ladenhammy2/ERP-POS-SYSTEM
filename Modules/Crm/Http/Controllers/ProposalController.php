<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Models\HRMbot\AuditLog;
use App\Support\BranchScope;
use App\Support\Idempotent;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Crm\Jobs\SendProposalEmail;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmFollowup;
use Modules\Crm\Models\CrmFollowupCategory;
use Modules\Crm\Models\CrmProposal;
use Modules\Crm\Services\ProposalMergeService;
use Modules\Crm\Support\BranchGuard;
use Modules\Crm\Support\ProposalAttachment;
use App\Support\TableParams;

class ProposalController extends Controller
{
    use ExportsTable;
    use SortsTable;

    protected function indexExportColumns(): array
    {
        return [
            ['key' => 'subject', 'label' => __('Subject')],
            ['key' => 'contact.display_name', 'label' => __('Contact')],
            ['key' => 'template.subject', 'label' => __('Template')],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'sent_at', 'label' => __('Sent'), 'format' => 'date'],
            ['key' => 'created_at', 'label' => __('Created'), 'format' => 'date'],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = CrmProposal::query()
            ->with(['contact:id,first_name,last_name,company_name,email', 'template:id,subject'])
            ->leftJoin('crm_leads_and_customers as contacts', 'crm_proposals.contact_id', '=', 'contacts.id')
            ->leftJoin('crm_proposal_templates as templates', 'crm_proposals.template_id', '=', 'templates.id')
            ->select('crm_proposals.*')
            ->selectRaw("COALESCE(NULLIF(TRIM(CONCAT(IFNULL(contacts.first_name, ''), ' ', IFNULL(contacts.last_name, ''))), ''), contacts.company_name, CONCAT('#', contacts.id)) as contact_display_name");

        // Assigned-only tier — users without crm.view_all see proposals
        // they created or proposals on their own contacts.
        $user = Auth::user();
        if (! $user?->hasPermission('crm.view_all')) {
            $user
                ? $query->where(function ($q) use ($user) {
                    $q->where('crm_proposals.created_by', $user->id)
                        ->orWhere('contacts.assigned_to', $user->id)
                        ->orWhere('contacts.created_by', $user->id);
                })
                : $query->whereRaw('1 = 0');
        }

        if ($request->filled('contact_id')) {
            $query->where('crm_proposals.contact_id', $request->contact_id);
        }
        if ($request->filled('status')) {
            $query->where('crm_proposals.status', $request->status);
        }
        if ($request->filled('branch_id')) {
            BranchScope::assertCanAccess((int) $request->branch_id);
            $query->where('crm_proposals.branch_id', $request->integer('branch_id'));
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('crm_proposals.subject', 'like', "%{$search}%")
                    ->orWhere('contacts.first_name', 'like', "%{$search}%")
                    ->orWhere('contacts.last_name', 'like', "%{$search}%")
                    ->orWhere('contacts.company_name', 'like', "%{$search}%")
                    ->orWhere('templates.subject', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'subject' => 'crm_proposals.subject',
            'contact' => 'contact_display_name',
            'template' => 'templates.subject',
            'status' => 'crm_proposals.status',
            'sent_at' => 'crm_proposals.sent_at',
            'created_at' => 'crm_proposals.created_at',
        ], 'crm_proposals.created_at', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->indexExportColumns(), 'crm-proposals', 'CRM Proposals')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    public function store(Request $request, ProposalMergeService $merger): JsonResponse
    {
        if ($existing = Idempotent::existing(CrmProposal::class, $request)) {
            return response()->json([
                'message' => __('Proposal already created.'),
                'data' => $existing->fresh('contact:id,first_name,last_name,company_name'),
                'replayed' => true,
            ], 200);
        }

        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'contact_id' => ['required', Rule::exists('crm_leads_and_customers', 'id')->where('company_id', $companyId)],
            'template_id' => ['nullable', Rule::exists('crm_proposal_templates', 'id')->where('company_id', $companyId)],
            'proforma_id' => ['nullable', Rule::exists('proformas', 'id')->where('company_id', $companyId)],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:100000'],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('company_id', $companyId)],
        ]);

        if ($resp = BranchGuard::check($request, creating: true)) {
            return $resp;
        }

        $this->assertRelatedVisible($validated);

        $proposal = Idempotent::run($request, CrmProposal::class, fn () => DB::transaction(function () use ($validated, $merger, $request) {
            $proposal = CrmProposal::create([
                ...$validated,
                ...Idempotent::attribute($request),
                'created_by' => Auth::id(),
            ]);

            // Render merge tags against the contact immediately so the
            // stored body is the final document text.
            $proposal->update([
                'subject' => $merger->renderSubject($proposal->subject, $proposal->contact, $proposal),
                'body' => $merger->render($proposal->body, $proposal->contact, $proposal),
            ]);

            if ($proposal->wasRecentlyCreated) {
                $this->logAudit('created', $proposal);
            }

            return $proposal;
        }));

        return response()->json(['message' => __('Proposal created.'), 'data' => $proposal->fresh('contact:id,first_name,last_name,company_name')], 201);
    }

    public function show(CrmProposal $proposal): JsonResponse
    {
        return response()->json([
            'data' => $proposal->load([
                'contact:id,first_name,last_name,company_name,email,mobile',
                'template:id,subject',
                'proforma:id,proforma_number,grand_total,status',
                'creator:id,name',
            ]),
        ]);
    }

    public function update(Request $request, CrmProposal $proposal, ProposalMergeService $merger): JsonResponse
    {
        if (! in_array($proposal->status, ['draft', 'revised'])) {
            return response()->json(['message' => __('Only draft or revised proposals can be edited.')], 422);
        }

        $companyId = (int) session('current_company_id');
        $oldValues = $proposal->getAttributes();

        $validated = $request->validate([
            'contact_id' => ['sometimes', Rule::exists('crm_leads_and_customers', 'id')->where('company_id', $companyId)],
            'template_id' => ['nullable', Rule::exists('crm_proposal_templates', 'id')->where('company_id', $companyId)],
            'proforma_id' => ['nullable', Rule::exists('proformas', 'id')->where('company_id', $companyId)],
            'subject' => ['sometimes', 'string', 'max:255'],
            'body' => ['sometimes', 'string', 'max:100000'],
        ]);

        $this->assertRelatedVisible($validated);

        DB::transaction(function () use ($proposal, $validated, $merger, $oldValues) {
            $proposal->update($validated);
            $proposal->update([
                'subject' => $merger->renderSubject($proposal->subject, $proposal->contact, $proposal),
                'body' => $merger->render($proposal->body, $proposal->contact, $proposal),
            ]);

            $this->logAudit('updated', $proposal, $oldValues);
        });

        return response()->json(['message' => __('Proposal updated.'), 'data' => $proposal->fresh()]);
    }

    public function destroy(CrmProposal $proposal): JsonResponse
    {
        if ($proposal->status === 'sent') {
            return response()->json(['message' => __('Sent proposals cannot be deleted — revise or decline instead.')], 422);
        }

        DB::transaction(function () use ($proposal) {
            $this->logAudit('deleted', $proposal);
            $proposal->delete();
        });

        return response()->json(['message' => __('Proposal deleted.')]);
    }

    public function updateStatus(Request $request, CrmProposal $proposal): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['draft', 'sent', 'accepted', 'declined', 'revised'])],
        ]);

        $oldValues = $proposal->getAttributes();

        DB::transaction(function () use ($proposal, $validated, $oldValues) {
            $proposal->update(['status' => $validated['status']]);
            $this->logAudit($validated['status'], $proposal, $oldValues);
        });

        return response()->json(['message' => __('Proposal marked :status.', ['status' => $validated['status']]), 'data' => $proposal->fresh()]);
    }

    public function pdf(CrmProposal $proposal)
    {
        $proposal->load(['contact', 'proforma.items.product:id,name,sku', 'company']);

        $pdf = Pdf::loadView('crm::proposal', [
            'proposal' => $proposal,
            'contact' => $proposal->contact,
            'company' => $proposal->company,
        ]);

        return $pdf->stream("proposal-{$proposal->id}.pdf");
    }

    /**
     * Combined create-and-send endpoint: creates the proposal record,
     * queues the email job, then applies life-stage/follow-up side-effects.
     */
    public function createAndSend(Request $request, ProposalMergeService $merger): JsonResponse
    {
        // Replayed create-and-send — the original request already created
        // the proposal AND dispatched the email; replaying must not send
        // a second copy.
        if ($existing = Idempotent::existing(CrmProposal::class, $request)) {
            return response()->json([
                'message' => __('Proposal already queued for delivery.'),
                'data' => $existing->fresh('contact:id,first_name,last_name,company_name'),
                'queued' => true,
                'replayed' => true,
            ], 200);
        }

        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'contact_id' => ['required', Rule::exists('crm_leads_and_customers', 'id')->where('company_id', $companyId)],
            'template_id' => ['nullable', Rule::exists('crm_proposal_templates', 'id')->where('company_id', $companyId)],
            'proforma_id' => ['nullable', Rule::exists('proformas', 'id')->where('company_id', $companyId)],
            'email' => ['nullable', 'email', 'max:255'],
            'recipient_confirmed' => ['nullable', 'boolean'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:100000'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['string', 'max:500', ProposalAttachment::rule()],
            'update_life_stage' => ['nullable', 'boolean'],
            'target_life_stage_id' => ['nullable', 'required_if:update_life_stage,true', Rule::exists('crm_life_stages', 'id')->where('company_id', $companyId)],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('company_id', $companyId)],
        ]);

        if ($resp = BranchGuard::check($request, creating: true)) {
            return $resp;
        }

        $this->assertRelatedVisible($validated);

        $proposal = Idempotent::run($request, CrmProposal::class, fn () => DB::transaction(function () use ($validated, $companyId, $merger, $request) {
            $proposal = CrmProposal::create([
                'company_id' => $companyId,
                // Submitted branch wins — BranchGuard already authorized it;
                // when absent the key stays out so the model hook defaults.
                ...(array_key_exists('branch_id', $validated)
                    ? ['branch_id' => $validated['branch_id']]
                    : ['branch_id' => session('current_branch_id')]),
                'contact_id' => $validated['contact_id'],
                'template_id' => $validated['template_id'] ?? null,
                'proforma_id' => $validated['proforma_id'] ?? null,
                'subject' => $validated['subject'],
                'body' => $validated['body'],
                'attachments' => $this->normalizedAttachments($validated),
                'status' => 'draft',
                'created_by' => Auth::id(),
                ...Idempotent::attribute($request),
            ]);

            // Resolve merge tags typed manually (template previews already
            // arrive rendered, so this is a no-op for them).
            $proposal->update([
                'subject' => $merger->renderSubject($proposal->subject, $proposal->contact, $proposal),
                'body' => $merger->render($proposal->body, $proposal->contact, $proposal),
            ]);
            if ($proposal->wasRecentlyCreated) {
                $this->logAudit('created', $proposal);
            }

            return $proposal;
        }));

        return $this->finalizeSend($request, $proposal, $validated, 201);
    }

    public function send(Request $request, CrmProposal $proposal): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['nullable', 'email', 'max:255'],
            'recipient_confirmed' => ['nullable', 'boolean'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['string', 'max:500', ProposalAttachment::rule()],
            'update_life_stage' => ['nullable', 'boolean'],
            'target_life_stage_id' => ['nullable', 'required_if:update_life_stage,true', Rule::exists('crm_life_stages', 'id')->where('company_id', $proposal->company_id)],
        ]);

        $validated['attachments'] = $this->normalizedAttachments($validated) ?? [];

        return $this->finalizeSend($request, $proposal, $validated);
    }

    /**
     * Resolve the recipient, queue the email job, mark the proposal sent,
     * and apply the post-send side-effects (life-stage update + CRM
     * activity entry).
     */
    private function finalizeSend(Request $request, CrmProposal $proposal, array $validated, int $status = 200): JsonResponse
    {
        $proposal->loadMissing('contact');

        $recipient = $validated['email'] ?? $proposal->contact?->email;
        if (! $recipient) {
            return response()->json(['message' => __('No recipient email — provide one or set an email on the contact.')], 422);
        }

        // Sending a proposal (contact details + pricing) to an address that
        // isn't the contact's is an exfiltration path — it must be a
        // deliberate, audited choice, not a mistyped email.
        $storedEmail = $proposal->contact?->email;
        $recipientOverride = ! empty($validated['email'])
            && $storedEmail
            && strcasecmp(trim((string) $validated['email']), trim((string) $storedEmail)) !== 0;

        if ($recipientOverride && empty($validated['recipient_confirmed'])) {
            return response()->json([
                'message' => __('Recipient differs from the contact\'s stored email (:email) — confirm to send to an external address.', ['email' => $storedEmail]),
                'recipient_override' => true,
            ], 422);
        }

        // Proposals carry PII and pricing — cap outbound sends per user to
        // blunt scripted exfiltration through this endpoint.
        $throttleKey = 'crm-proposal-send:'.Auth::id();
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($throttleKey, 10)) {
            return response()->json(['message' => __('Too many proposal sends — try again later.')], 429);
        }
        \Illuminate\Support\Facades\RateLimiter::hit($throttleKey, 3600);

        SendProposalEmail::dispatch($proposal->id, $recipient, $validated['attachments'] ?? []);

        $oldValues = $proposal->getAttributes();

        // The status flip, side-effects and audit row commit atomically —
        // a failed write anywhere rolls back the "sent" marker too.
        DB::transaction(function () use ($proposal, $validated, $oldValues, $recipient, $recipientOverride, $storedEmail) {
            $proposal->update(['status' => 'sent', 'sent_at' => now()]);

            if (! empty($validated['update_life_stage']) && ! empty($validated['target_life_stage_id'])) {
                $proposal->contact?->update(['life_stage_id' => $validated['target_life_stage_id']]);
            }

            // CRM activity entry — "Proposal sent" under the Email category.
            if ($proposal->contact) {
                $emailCategory = CrmFollowupCategory::withoutGlobalScopes()
                    ->where('company_id', $proposal->company_id)
                    ->whereRaw('LOWER(name) = ?', ['email'])
                    ->first();

                CrmFollowup::create([
                    'company_id' => $proposal->company_id,
                    'branch_id' => $proposal->branch_id,
                    'contact_id' => $proposal->contact_id,
                    'category_id' => $emailCategory?->id,
                    'title' => 'Proposal sent',
                    'description' => "Proposal \"{$proposal->subject}\" sent to {$recipient}.",
                    'start_datetime' => now(),
                    'end_datetime' => now(),
                    'status' => 'completed',
                    'type' => $proposal->contact->type === 'customer' ? 'customer_followup' : 'lead_followup',
                    'assigned_to' => Auth::id(),
                    'created_by' => Auth::id(),
                ]);
            }

            $this->logAudit('sent', $proposal, $oldValues,
                "to {$recipient}".($recipientOverride ? " (override — contact email: {$storedEmail})" : ''));
        });

        return response()->json([
            'message' => __('Proposal queued for delivery to :email.', ['email' => $recipient]),
            'data' => $proposal->fresh('contact:id,first_name,last_name,company_name'),
            'queued' => true,
        ], $status);
    }

    /**
     * Canonicalize validated attachment strings to bare disk paths under
     * the proposal-attachments prefix (regex already guarantees shape —
     * normalize strips any legacy /storage/ url prefix).
     */
    private function normalizedAttachments(array $validated, ?int $companyId = null): ?array
    {
        if (empty($validated['attachments'])) {
            return null;
        }

        $paths = array_values(array_map(
            fn ($p) => ProposalAttachment::normalize($p),
            $validated['attachments']
        ));

        // The prefix is shared across tenants — only own-uploaded
        // (company subdir) or already-referenced paths may be attached.
        ProposalAttachment::assertAccessible(
            $paths,
            $companyId ?? (int) session('current_company_id')
        );

        return $paths;
    }

    /**
     * exists rules verify company only — contact/proforma must also sit
     * inside the user's branch scope so restricted users can't link
     * foreign-branch records onto their proposals.
     */
    private function assertRelatedVisible(array $validated): void
    {
        if (! empty($validated['contact_id'])) {
            abort_unless(
                CrmContact::whereKey($validated['contact_id'])->exists(),
                422,
                'Contact is not accessible in your assigned branches'
            );
        }

        if (! empty($validated['proforma_id'])) {
            abort_unless(
                \App\Models\POSbot\Proforma::whereKey($validated['proforma_id'])->exists(),
                422,
                'Proforma is not accessible in your assigned branches'
            );
        }
    }

    private function logAudit(string $action, CrmProposal $proposal, ?array $oldValues = null, string $detail = ''): void
    {
        AuditLog::create([
            'company_id' => $proposal->company_id ?? session('current_company_id'),
            'branch_id' => $proposal->branch_id, // NULL stays NULL (company-level subject)
            'user_id' => Auth::id(),
            'module' => 'crm_proposal',
            'action' => $action,
            'subject_type' => 'CrmProposal',
            'subject_id' => $proposal->id,
            'subject_name' => $proposal->subject,
            'description' => "CRM proposal {$proposal->subject} {$action}".($detail !== '' ? " — {$detail}" : ''),
            'old_values' => $oldValues,
            'new_values' => $proposal->fresh()->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
