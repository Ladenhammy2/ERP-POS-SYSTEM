<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Models\HRMbot\AuditLog;
use App\Support\BranchScope;
use App\Support\Idempotent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmFollowup;
use Modules\Crm\Services\FollowupService;
use Modules\Crm\Support\BranchGuard;
use App\Support\TableParams;

class FollowupController extends Controller
{
    use ExportsTable;
    use SortsTable;

    protected function indexExportColumns(): array
    {
        return [
            ['key' => 'title', 'label' => __('Title')],
            ['key' => 'contact.display_name', 'label' => __('Contact')],
            ['key' => 'type', 'label' => __('Type')],
            ['key' => 'category.name', 'label' => __('Category')],
            ['key' => 'start_datetime', 'label' => __('Start'), 'format' => 'datetime'],
            ['key' => 'end_datetime', 'label' => __('End'), 'format' => 'datetime'],
            ['key' => 'sale.invoice_no', 'label' => __('Invoice')],
            ['key' => 'assignee.name', 'label' => __('Assigned')],
            ['key' => 'status', 'label' => __('Status')],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = CrmFollowup::query()
            ->with(['contact:id,first_name,last_name,company_name,type', 'category:id,name,color_code', 'assignee:id,name', 'sale:id,invoice_no'])
            ->leftJoin('crm_leads_and_customers as contacts', 'crm_followups.contact_id', '=', 'contacts.id')
            ->leftJoin('crm_followup_categories as categories', 'crm_followups.category_id', '=', 'categories.id')
            ->leftJoin('users as assignees', 'crm_followups.assigned_to', '=', 'assignees.id')
            ->leftJoin('sales as sales', 'crm_followups.sale_id', '=', 'sales.id')
            ->select('crm_followups.*')
            ->selectRaw("COALESCE(NULLIF(TRIM(CONCAT(IFNULL(contacts.first_name, ''), ' ', IFNULL(contacts.last_name, ''))), ''), contacts.company_name, CONCAT('#', contacts.id)) as contact_display_name");

        // Assigned-only tier (see ContactController) — without
        // crm.view_all the user sees their own follow-ups, which also
        // stops them reading foreign contacts through the join.
        $user = Auth::user();
        if (! $user?->hasPermission('crm.view_all')) {
            $user
                ? $query->where(function ($q) use ($user) {
                    $q->where('crm_followups.assigned_to', $user->id)
                        ->orWhere('crm_followups.created_by', $user->id);
                })
                : $query->whereRaw('1 = 0');
        }

        if ($request->filled('contact_id')) {
            $query->where('crm_followups.contact_id', $request->contact_id);
        }
        if ($request->filled('assigned_to')) {
            $query->where('crm_followups.assigned_to', $request->assigned_to);
        }
        if ($request->filled('status')) {
            $query->where('crm_followups.status', $request->status);
        }
        if ($request->filled('type')) {
            $query->where('crm_followups.type', $request->type);
        }
        if ($request->filled('category_id')) {
            $query->where('crm_followups.category_id', $request->category_id);
        }
        if ($request->filled('branch_id')) {
            BranchScope::assertCanAccess((int) $request->branch_id);
            $query->where('crm_followups.branch_id', $request->integer('branch_id'));
        }
        if ($request->filled('start_date')) {
            $query->where('start_datetime', '>=', $request->start_date.' 00:00:00');
        }
        if ($request->filled('end_date')) {
            $query->where('start_datetime', '<=', $request->end_date.' 23:59:59');
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('crm_followups.title', 'like', "%{$search}%")
                    ->orWhere('crm_followups.description', 'like', "%{$search}%")
                    ->orWhere('contacts.first_name', 'like', "%{$search}%")
                    ->orWhere('contacts.last_name', 'like', "%{$search}%")
                    ->orWhere('contacts.company_name', 'like', "%{$search}%")
                    ->orWhere('categories.name', 'like', "%{$search}%")
                    ->orWhere('assignees.name', 'like', "%{$search}%")
                    ->orWhere('sales.invoice_no', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'title' => 'crm_followups.title',
            'contact' => 'contact_display_name',
            'type' => 'crm_followups.type',
            'category' => 'categories.name',
            'start_datetime' => 'crm_followups.start_datetime',
            'end_datetime' => 'crm_followups.end_datetime',
            'sale' => 'sales.invoice_no',
            'assignee' => 'assignees.name',
            'status' => 'crm_followups.status',
        ], 'crm_followups.start_datetime', 'asc');

        if ($resp = $this->maybeExport($request, $query, $this->indexExportColumns(), 'crm-followups', 'CRM Follow-ups')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 50);

        return response()->json($query->paginate($perPage));
    }

    public function store(Request $request, FollowupService $service): JsonResponse
    {
        // Replayed submission — the request's first row already exists.
        if ($existing = Idempotent::existing(CrmFollowup::class, $request)) {
            return response()->json([
                'message' => __('Follow-up already created.'),
                'data' => $existing->fresh(['category:id,name,color_code', 'assignee:id,name']),
                'occurrences' => 1,
                'replayed' => true,
            ], 200);
        }

        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'contact_id' => ['required', Rule::exists('crm_leads_and_customers', 'id')->where('company_id', $companyId)],
            'sale_id' => ['nullable', Rule::exists('sales', 'id')->where('company_id', $companyId)],
            'category_id' => ['nullable', Rule::exists('crm_followup_categories', 'id')->where('company_id', $companyId)],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'start_datetime' => ['required', 'date'],
            'end_datetime' => ['nullable', 'date', 'after_or_equal:start_datetime'],
            'type' => ['required', Rule::in(['lead_followup', 'customer_followup', 'invoice_followup'])],
            'is_recurring' => ['nullable', 'boolean'],
            'recurrence_interval' => ['nullable', 'integer', 'min:1', 'max:365', 'required_if:is_recurring,true'],
            'recurrence_type' => ['nullable', Rule::in(['days', 'weeks', 'months']), 'required_if:is_recurring,true'],
            'assigned_to' => ['nullable', \App\Support\TenantRule::companyUser()],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('company_id', $companyId)],
        ]);

        if ($resp = BranchGuard::check($request, creating: true)) {
            return $resp;
        }

        // exists rules only verify company — linked records must also be
        // inside the user's branch scope (visible via the global scope).
        $this->assertRelatedVisible($validated['contact_id'], $validated['sale_id'] ?? null);

        $validated['created_by'] = Auth::id();
        $validated['assigned_to'] ??= Auth::id();
        $validated = [...$validated, ...Idempotent::attribute($request)];

        // The key rides only the FIRST materialized row (the service unsets
        // it on recurrences) — a dup-key race loser replays the winner.
        $created = null;
        $followup = Idempotent::run($request, CrmFollowup::class, function () use ($service, $validated, &$created) {
            return DB::transaction(function () use ($service, $validated, &$created) {
                $created = $service->create($validated);
                $first = $created->first();
                if ($first->wasRecentlyCreated) {
                    $this->logAudit('created', $first);
                }

                return $first;
            });
        });
        $count = $created?->count() ?? 1;

        return response()->json([
            'message' => $count > 1
                ? __('Follow-up created with :count occurrences.', ['count' => $count])
                : __('Follow-up created successfully.'),
            'data' => $followup->fresh(['category:id,name,color_code', 'assignee:id,name']),
            'occurrences' => $count,
        ], 201);
    }

    public function update(Request $request, CrmFollowup $followup): JsonResponse
    {
        $this->authorizeFollowupVisible($followup);

        $companyId = (int) session('current_company_id');
        $oldValues = $followup->getAttributes();

        $validated = $request->validate([
            'contact_id' => ['sometimes', Rule::exists('crm_leads_and_customers', 'id')->where('company_id', $companyId)],
            'sale_id' => ['nullable', Rule::exists('sales', 'id')->where('company_id', $companyId)],
            'category_id' => ['nullable', Rule::exists('crm_followup_categories', 'id')->where('company_id', $companyId)],
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'start_datetime' => ['sometimes', 'date'],
            'end_datetime' => ['nullable', 'date', 'after_or_equal:start_datetime'],
            'status' => ['sometimes', Rule::in(['scheduled', 'completed', 'cancelled', 'overdue'])],
            'type' => ['sometimes', Rule::in(['lead_followup', 'customer_followup', 'invoice_followup'])],
            'assigned_to' => ['nullable', \App\Support\TenantRule::companyUser()],
        ]);

        $this->assertRelatedVisible($validated['contact_id'] ?? null, $validated['sale_id'] ?? null);

        DB::transaction(function () use ($followup, $validated, $oldValues) {
            $followup->update($validated);
            $this->logAudit('updated', $followup, $oldValues);
        });

        return response()->json([
            'message' => __('Follow-up updated successfully.'),
            'data' => $followup->fresh(['category:id,name,color_code', 'assignee:id,name']),
        ]);
    }

    public function updateStatus(Request $request, CrmFollowup $followup): JsonResponse
    {
        $this->authorizeFollowupVisible($followup);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['scheduled', 'completed', 'cancelled', 'overdue'])],
        ]);

        $oldValues = $followup->getAttributes();

        DB::transaction(function () use ($followup, $validated, $oldValues) {
            $followup->update($validated);
            $this->logAudit($validated['status'], $followup, $oldValues);
        });

        return response()->json([
            'message' => __('Follow-up marked :status.', ['status' => $validated['status']]),
            'data' => $followup->fresh(),
        ]);
    }

    public function destroy(CrmFollowup $followup): JsonResponse
    {
        $this->authorizeFollowupVisible($followup);

        DB::transaction(function () use ($followup) {
            $this->logAudit('deleted', $followup);
            $followup->delete();
        });

        return response()->json(['message' => __('Follow-up deleted successfully.')]);
    }

    /**
     * Assigned-only tier on writes — mirrors ContactController:
     * without crm.view_all a user may only mutate follow-ups they own
     * (assigned to them or created by them). Bound-model scoping already
     * 404s foreign branches/companies; this covers the same-slice case.
     */
    private function authorizeFollowupVisible(CrmFollowup $followup): void
    {
        $user = Auth::user();

        abort_unless(
            $user && (
                $user->hasPermission('crm.view_all')
                || $followup->assigned_to === $user->id
                || $followup->created_by === $user->id
            ),
            404
        );
    }

    private function assertRelatedVisible(?int $contactId, ?int $saleId): void
    {
        if ($contactId) {
            abort_unless(
                CrmContact::whereKey($contactId)->exists(),
                422,
                'Contact is not accessible in your assigned branches'
            );
        }

        if ($saleId) {
            abort_unless(
                \App\Models\POSbot\Sale::whereKey($saleId)->exists(),
                422,
                'Sale is not accessible in your assigned branches'
            );
        }
    }

    private function logAudit(string $action, CrmFollowup $followup, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $followup->company_id ?? session('current_company_id'),
            'branch_id' => $followup->branch_id, // NULL stays NULL (company-level subject)
            'user_id' => Auth::id(),
            'module' => 'crm_followup',
            'action' => $action,
            'subject_type' => 'CrmFollowup',
            'subject_id' => $followup->id,
            'subject_name' => $followup->title,
            'description' => "CRM follow-up {$followup->title} {$action}",
            'old_values' => $oldValues,
            'new_values' => $followup->fresh()->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
