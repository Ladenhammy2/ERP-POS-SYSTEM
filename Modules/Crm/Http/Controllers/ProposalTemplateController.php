<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Crm\Models\CrmProposalTemplate;
use Modules\Crm\Support\ProposalAttachment;

class ProposalTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => CrmProposalTemplate::withCount('proposals')->latest()->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:65535'],
            'attachments' => ['nullable', 'array', 'max:20'],
            'attachments.*' => ['string', 'max:500', ProposalAttachment::rule()],
        ]);

        // Store canonical disk paths, not whatever string the client sent
        // (legacy requests may carry a /storage/-prefixed url).
        if (! empty($validated['attachments'])) {
            $validated['attachments'] = array_values(array_map(
                fn ($p) => ProposalAttachment::normalize($p),
                $validated['attachments']
            ));
            ProposalAttachment::assertAccessible(
                $validated['attachments'],
                (int) session('current_company_id')
            );
        }

        $validated['created_by'] = Auth::id();

        $template = DB::transaction(function () use ($validated) {
            $template = CrmProposalTemplate::create($validated);
            $this->logAudit('created', $template);

            return $template;
        });

        return response()->json(['message' => __('Template created.'), 'data' => $template], 201);
    }

    public function update(Request $request, CrmProposalTemplate $proposalTemplate): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['sometimes', 'string', 'max:255'],
            'body' => ['sometimes', 'string', 'max:65535'],
            'attachments' => ['nullable', 'array', 'max:20'],
            'attachments.*' => ['string', 'max:500', ProposalAttachment::rule()],
        ]);

        if (! empty($validated['attachments'])) {
            $validated['attachments'] = array_values(array_map(
                fn ($p) => ProposalAttachment::normalize($p),
                $validated['attachments']
            ));
            ProposalAttachment::assertAccessible(
                $validated['attachments'],
                $proposalTemplate->company_id
            );
        }

        $oldValues = $proposalTemplate->getAttributes();

        DB::transaction(function () use ($proposalTemplate, $validated, $oldValues) {
            $proposalTemplate->update($validated);
            $this->logAudit('updated', $proposalTemplate, $oldValues);
        });

        return response()->json(['message' => __('Template updated.'), 'data' => $proposalTemplate]);
    }

    public function destroy(CrmProposalTemplate $proposalTemplate): JsonResponse
    {
        $oldValues = $proposalTemplate->getAttributes();

        DB::transaction(function () use ($proposalTemplate, $oldValues) {
            $this->logAudit('deleted', $proposalTemplate, $oldValues);
            $proposalTemplate->delete();
        });

        return response()->json(['message' => __('Template deleted.')]);
    }

    private function logAudit(string $action, CrmProposalTemplate $template, ?array $oldValues = null): void
    {
        \App\Models\HRMbot\AuditLog::create([
            'company_id' => $template->company_id ?? session('current_company_id'),
            'branch_id' => null, // company-level subject
            'user_id' => Auth::id(),
            'module' => 'crm_proposal_template',
            'action' => $action,
            'subject_type' => 'CrmProposalTemplate',
            'subject_id' => $template->id,
            'subject_name' => $template->subject,
            'description' => "CRM proposal template {$template->subject} {$action}",
            'old_values' => $oldValues,
            'new_values' => $action === 'deleted' ? null : $template->fresh()->getAttributes(),
        ]);
    }

    /**
     * Preview a template with merge tags resolved against a contact —
     * returns parsed subject + body for the compose form.
     */
    public function render(Request $request, \Modules\Crm\Services\ProposalMergeService $merger): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'template_id' => ['required', \Illuminate\Validation\Rule::exists('crm_proposal_templates', 'id')->where('company_id', $companyId)],
            'contact_id' => ['required', \Illuminate\Validation\Rule::exists('crm_leads_and_customers', 'id')->where('company_id', $companyId)],
        ]);

        $template = CrmProposalTemplate::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail($validated['template_id']);
        // Scoped lookup — merge tags substitute real PII, so the contact
        // must sit inside the caller's branch slice (not merely the
        // company) like assertRelatedVisible enforces on proposals.
        $contact = \Modules\Crm\Models\CrmContact::whereKey($validated['contact_id'])
            ->firstOrFail();

        // Unsaved stub so {proposal_*} tags preview against this template.
        $stub = new \Modules\Crm\Models\CrmProposal([
            'subject' => $template->subject,
            'company_id' => $companyId,
            'contact_id' => $contact->id,
            'template_id' => $template->id,
        ]);

        return response()->json([
            'data' => [
                'subject' => $merger->renderSubject($template->subject, $contact, $stub),
                'body' => $merger->render($template->body, $contact, $stub),
            ],
        ]);
    }

    /**
     * Upload a proposal attachment. Files land on the PRIVATE disk —
     * nothing here is web-served (public storage executes/serves whatever
     * lands in it), so downloads go through downloadAttachment() and
     * emails read the file straight from disk.
     */
    public function uploadAttachment(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file'],
        ]);

        // Company-scoped upload dir — the stored path itself names the
        // owning tenant, so attach/send can verify without a registry.
        // 'attachment' preset + zip: proposals legitimately bundle archives;
        // binary payloads pass through MIME-verified, images re-encode.
        $stored = \App\Support\SecureUpload::handle($request->file('file'), 'attachment', [
            'mimes' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv',
                        'png', 'jpg', 'jpeg', 'gif', 'webp', 'zip'],
            'dir' => rtrim(ProposalAttachment::companyPrefix((int) session('current_company_id')), '/'),
            'company_id' => (int) session('current_company_id'),
        ]);

        return response()->json([
            'path' => $stored->storage_key,
            'name' => $stored->original_name,
        ], 201);
    }

    /**
     * Authenticated download for a stored attachment. The path must
     * normalize under the proposal-attachments prefix AND be referenced
     * by a proposal/template owned by the session company — so a valid
     * path belonging to another tenant is a 404, not a file.
     */
    public function downloadAttachment(Request $request)
    {
        $validated = $request->validate([
            'path' => ['required', 'string', 'max:500'],
        ]);

        $diskPath = ProposalAttachment::normalize($validated['path']);
        abort_unless($diskPath, 422, 'Invalid attachment path');

        $companyId = (int) session('current_company_id');

        $referenced = DB::table('crm_proposals')
                ->where('company_id', $companyId)
                ->whereJsonContains('attachments', $diskPath)->exists()
            || DB::table('crm_proposal_templates')
                ->where('company_id', $companyId)
                ->whereJsonContains('attachments', $diskPath)->exists();

        abort_unless($referenced, 404);

        $disk = ProposalAttachment::disk($diskPath);
        abort_unless($disk, 404);

        return Storage::disk($disk)->download($diskPath, basename($diskPath), [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
