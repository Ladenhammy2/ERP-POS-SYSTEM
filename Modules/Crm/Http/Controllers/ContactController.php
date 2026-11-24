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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Services\AutoAssignService;
use Modules\Crm\Services\LeadConversionService;
use Modules\Crm\Support\BranchGuard;
use App\Support\TableParams;

class ContactController extends Controller
{
    use ExportsTable;
    use SortsTable;

    protected function indexExportColumns(bool $masked = false): array
    {
        return [
            ['key' => 'display_name', 'label' => __('Name')],
            ['key' => 'company_name', 'label' => __('Company')],
            ['key' => 'type', 'label' => __('Type')],
            ['key' => 'source.name', 'label' => __('Source')],
            ['key' => 'lifeStage.name', 'label' => __('Stage')],
            ['key' => 'assignee.name', 'label' => __('Assigned')],
            ['key' => 'mobile', 'label' => __('Mobile'), 'value' => fn ($r) => $masked ? self::maskPhone($r->mobile) : $r->mobile],
            ['key' => 'email', 'label' => __('Email'), 'value' => fn ($r) => $masked ? self::maskEmail($r->email) : $r->email],
        ];
    }

    private static function maskPhone(?string $phone): ?string
    {
        if (! $phone) {
            return $phone;
        }
        $len = mb_strlen($phone);

        return $len <= 4 ? str_repeat('*', $len) : str_repeat('*', $len - 4).mb_substr($phone, -4);
    }

    private static function maskEmail(?string $email): ?string
    {
        if (! $email || ! str_contains($email, '@')) {
            return $email ? '***' : $email;
        }
        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 2).'***@'.$domain;
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $displayNameSql = DB::getDriverName() === 'mysql'
            ? "COALESCE(NULLIF(TRIM(CONCAT(IFNULL(crm_leads_and_customers.first_name, ''), ' ', IFNULL(crm_leads_and_customers.last_name, ''))), ''), crm_leads_and_customers.company_name, CONCAT('#', crm_leads_and_customers.id)) as display_name"
            : "COALESCE(NULLIF(TRIM(COALESCE(crm_leads_and_customers.first_name, '') || ' ' || COALESCE(crm_leads_and_customers.last_name, '')), ''), crm_leads_and_customers.company_name, '#' || crm_leads_and_customers.id) as display_name";

        $query = CrmContact::query()
            ->with(['source:id,name', 'lifeStage:id,name,display_order', 'assignee:id,name'])
            ->leftJoin('crm_sources as sources', 'crm_leads_and_customers.source_id', '=', 'sources.id')
            ->leftJoin('crm_life_stages as life_stages', 'crm_leads_and_customers.life_stage_id', '=', 'life_stages.id')
            ->leftJoin('users as assignees', 'crm_leads_and_customers.assigned_to', '=', 'assignees.id')
            ->select('crm_leads_and_customers.*')
            ->selectRaw($displayNameSql);

        $this->scopeAssignedOnly($query);

        if ($request->filled('type')) {
            $query->where('crm_leads_and_customers.type', $request->type);
        }
        if ($request->filled('source_id')) {
            $query->where('crm_leads_and_customers.source_id', $request->source_id);
        }
        if ($request->filled('life_stage_id')) {
            $query->where('crm_leads_and_customers.life_stage_id', $request->life_stage_id);
        }
        if ($request->filled('assigned_to')) {
            $query->where('crm_leads_and_customers.assigned_to', $request->assigned_to);
        }
        if ($request->filled('contact_status')) {
            $query->where('crm_leads_and_customers.contact_status', $request->contact_status);
        }
        if ($request->filled('branch_id')) {
            BranchScope::assertCanAccess((int) $request->branch_id);
            $query->where('crm_leads_and_customers.branch_id', $request->integer('branch_id'));
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('crm_leads_and_customers.first_name', 'like', "%{$search}%")
                    ->orWhere('crm_leads_and_customers.last_name', 'like', "%{$search}%")
                    ->orWhere('crm_leads_and_customers.company_name', 'like', "%{$search}%")
                    ->orWhere('crm_leads_and_customers.email', 'like', "%{$search}%")
                    ->orWhere('crm_leads_and_customers.mobile', 'like', "%{$search}%")
                    ->orWhere('sources.name', 'like', "%{$search}%")
                    ->orWhere('life_stages.name', 'like', "%{$search}%")
                    ->orWhere('assignees.name', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'name' => 'display_name',
            'company_name' => 'crm_leads_and_customers.company_name',
            'type' => 'crm_leads_and_customers.type',
            'source' => 'sources.name',
            'life_stage' => 'life_stages.name',
            'assigned_to' => 'assignees.name',
            'mobile' => 'crm_leads_and_customers.mobile',
            'email' => 'crm_leads_and_customers.email',
        ], 'crm_leads_and_customers.created_at', 'desc');

        if ($request->filled('export')) {
            // Contact exports are a PII exfiltration path — a dedicated
            // permission on top of export.view, plus a permanent audit row.
            abort_unless($request->user()?->hasPermission('crm.export'), 403);
            $masked = ! $request->user()->hasPermission('crm.manage');

            AuditLog::create([
                'company_id' => session('current_company_id'),
                'branch_id' => null, // bulk export — no single subject branch
                'user_id' => Auth::id(),
                'module' => 'crm_contact',
                'action' => 'exported',
                'subject_type' => 'CrmContact',
                'subject_name' => 'Contacts export',
                'description' => "CRM contacts exported as {$request->export}",
                'new_values' => [
                    'format' => $request->export,
                    'rows' => (clone $query)->toBase()->getCountForPagination(),
                    'pii_masked' => $masked,
                    'filters' => $request->only(['type', 'source_id', 'life_stage_id', 'assigned_to', 'contact_status', 'branch_id', 'search']),
                ],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $this->maybeExport($request, $query, $this->indexExportColumns($masked), 'crm-contacts', 'CRM Contacts');
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    /**
     * Form metadata — sources, stages, categories and assignable users,
     * all scoped to the active company.
     */
    public function meta(): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        $payload = Cache::remember('lookup:crm-contact-meta:' . sha1(json_encode([
            'company_id' => $companyId,
        ])), now()->addSeconds(60), function () use ($companyId) {
            return [
                'data' => [
                    'sources' => \Modules\Crm\Models\CrmSource::where('company_id', $companyId)
                        ->select('id', 'name')->orderBy('name')->get(),
                    'lifeStages' => \Modules\Crm\Models\CrmLifeStage::where('company_id', $companyId)
                        ->select('id', 'name', 'display_order')->orderBy('display_order')->get(),
                    'categories' => \Modules\Crm\Models\CrmFollowupCategory::where('company_id', $companyId)
                        ->select('id', 'name', 'color_code')->orderBy('name')->get(),
                    'users' => \App\Models\User::query()
                        ->where(function ($q) use ($companyId) {
                            $q->whereHas('companies', fn ($cq) => $cq->where('companies.id', $companyId))
                                ->orWhereHas('branches', fn ($bq) => $bq->whereHas('company', fn ($cq) => $cq->where('companies.id', $companyId)));
                        })
                        ->select('id', 'name')->orderBy('name')->get(),
                ],
            ];
        });

        return response()->json($payload);
    }

    public function store(Request $request, AutoAssignService $autoAssign): JsonResponse
    {
        // Replayed submission (double-click, network retry) — return the
        // contact this request already created instead of minting a twin.
        if ($existing = Idempotent::existing(CrmContact::class, $request)) {
            return response()->json([
                'message' => __('Contact already created.'),
                'data' => $existing->fresh(['source:id,name', 'lifeStage:id,name', 'assignee:id,name']),
                'duplicates' => [],
                'replayed' => true,
            ], 200);
        }

        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'type' => ['required', Rule::in(['lead', 'customer', 'supplier', 'both'])],
            'prefix' => ['nullable', 'string', 'max:20'],
            'first_name' => ['nullable', 'string', 'max:255', 'required_without:company_name'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255', 'required_without:first_name'],
            'email' => ['nullable', 'email', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'alternate_number' => ['nullable', 'string', 'max:30'],
            'tax_number' => ['nullable', 'string', 'max:50'],
            'source_id' => ['nullable', Rule::exists('crm_sources', 'id')->where('company_id', $companyId)],
            'life_stage_id' => ['nullable', Rule::exists('crm_life_stages', 'id')->where('company_id', $companyId)],
            'assigned_to' => ['nullable', \App\Support\TenantRule::companyUser()],
            'address_line_1' => ['nullable', 'string', 'max:1000'],
            'address_line_2' => ['nullable', 'string', 'max:1000'],
            'city' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:255'],
            'zip_code' => ['nullable', 'string', 'max:20'],
            'custom_field1' => ['nullable', 'string', 'max:1000'],
            'custom_field2' => ['nullable', 'string', 'max:1000'],
            'custom_field3' => ['nullable', 'string', 'max:1000'],
            'custom_field4' => ['nullable', 'string', 'max:1000'],
            'marketing_opt_in' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('company_id', $companyId)],
        ]);

        if ($resp = BranchGuard::check($request, creating: true)) {
            return $resp;
        }

        $validated['assigned_to'] ??= $autoAssign->resolveAssignee($companyId);
        $validated['created_by'] = Auth::id();

        // Possible duplicates are a warning, not a block — repeat
        // customers are normal, but the operator should see it.
        $duplicates = $this->findDuplicates($companyId, $validated);

        // Mutation + audit commit together — a failed audit insert rolls
        // the write back rather than leaving an untracked change, and a
        // duplicate-key race loser replays the winner's row via
        // Idempotent::run.
        $contact = Idempotent::run($request, CrmContact::class, fn () => DB::transaction(function () use ($validated, $request) {
            $contact = CrmContact::create([
                ...$validated,
                ...Idempotent::attribute($request),
            ]);
            if ($contact->wasRecentlyCreated) {
                $this->logAudit('created', $contact);
            }

            return $contact;
        }));

        return response()->json([
            'message' => __('Contact created successfully.'),
            'data' => $contact->fresh(['source:id,name', 'lifeStage:id,name', 'assignee:id,name']),
            'duplicates' => $duplicates,
        ], 201);
    }

    /**
     * Contacts sharing the normalized email or phone — checked
     * company-wide (a duplicate in another branch is still a duplicate).
     * REPLACE chains keep the phone comparison portable across MySQL
     * and SQLite; the same character set is stripped from the input.
     */
    private function findDuplicates(int $companyId, array $validated): array
    {
        $email = strtolower(trim((string) ($validated['email'] ?? '')));
        $phoneExpr = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(mobile,' ',''),'-',''),'+',''),'(',''),')','')";
        $phone = str_replace([' ', '-', '+', '(', ')'], '', (string) ($validated['mobile'] ?? ''));

        if ($email === '' && $phone === '') {
            return [];
        }

        $user = Auth::user();
        $viewAll = $user?->hasPermission('crm.view_all') ?? false;
        $accessible = \App\Support\BranchScope::accessibleIds();

        return CrmContact::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where(function ($q) use ($email, $phone, $phoneExpr) {
                if ($email !== '') {
                    $q->orWhereRaw('LOWER(email) = ?', [$email]);
                }
                if ($phone !== '') {
                    $q->orWhereRaw("{$phoneExpr} = ?", [$phone]);
                }
            })
            ->limit(5)
            ->get(['id', 'first_name', 'last_name', 'company_name', 'email', 'mobile', 'branch_id', 'assigned_to', 'created_by'])
            ->map(function ($c) use ($user, $viewAll, $accessible) {
                // The duplicate MATCH is company-wide by design — but the
                // preview must not leak PII for contacts the caller can't
                // see (foreign branch, or outside the assigned-only tier).
                $inBranchSlice = $accessible === null
                    || $c->branch_id === null
                    || in_array((int) $c->branch_id, $accessible, true);
                $visible = $inBranchSlice
                    && ($viewAll
                        || $c->assigned_to === $user?->id
                        || $c->created_by === $user?->id);

                return [
                    'id' => $c->id,
                    'name' => $visible
                        ? (trim("{$c->first_name} {$c->last_name}") ?: $c->company_name)
                        : null,
                    'email' => $visible ? $c->email : null,
                    'mobile' => $visible ? $c->mobile : null,
                ];
            })->values()->all();
    }

    public function show(CrmContact $contact): JsonResponse
    {
        $this->authorizeContactVisible($contact);

        $contact->load([
            'source:id,name',
            'lifeStage:id,name,display_order',
            'assignee:id,name',
            'branch:id,name',
            'customer:id,name,code',
            'portalLogin:id,contact_id,username,is_active,last_login_at',
            'followups' => fn ($q) => $q->with('category:id,name,color_code', 'assignee:id,name')->latest('start_datetime')->limit(100),
            'proposals' => fn ($q) => $q->with('creator:id,name')->latest()->limit(50),
        ]);

        // Invoices for converted contacts — module→core read.
        $sales = $contact->customer_id
            ? \App\Models\POSbot\Sale::where('customer_id', $contact->customer_id)
                ->select('id', 'invoice_no', 'sale_date', 'due_date', 'grand_total', 'balance_due', 'payment_status', 'status')
                ->latest('sale_date')->limit(50)->get()
            : collect();

        return response()->json(['data' => $contact, 'sales' => $sales]);
    }

    public function update(Request $request, CrmContact $contact): JsonResponse
    {
        $this->authorizeContactVisible($contact);

        $companyId = (int) session('current_company_id');
        $oldValues = $contact->getAttributes();

        $validated = $request->validate([
            'type' => ['sometimes', Rule::in(['lead', 'customer', 'supplier', 'both'])],
            'contact_status' => ['sometimes', Rule::in(['active', 'inactive', 'converted'])],
            'prefix' => ['nullable', 'string', 'max:20'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'alternate_number' => ['nullable', 'string', 'max:30'],
            'tax_number' => ['nullable', 'string', 'max:50'],
            'source_id' => ['nullable', Rule::exists('crm_sources', 'id')->where('company_id', $companyId)],
            'life_stage_id' => ['nullable', Rule::exists('crm_life_stages', 'id')->where('company_id', $companyId)],
            'assigned_to' => ['nullable', \App\Support\TenantRule::companyUser()],
            'address_line_1' => ['nullable', 'string', 'max:1000'],
            'address_line_2' => ['nullable', 'string', 'max:1000'],
            'city' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:255'],
            'zip_code' => ['nullable', 'string', 'max:20'],
            'custom_field1' => ['nullable', 'string', 'max:1000'],
            'custom_field2' => ['nullable', 'string', 'max:1000'],
            'custom_field3' => ['nullable', 'string', 'max:1000'],
            'custom_field4' => ['nullable', 'string', 'max:1000'],
            'marketing_opt_in' => ['nullable', 'boolean'],
            // Staff-settable opt-out — a customer asking in person or by
            // phone to stop receiving campaigns is honored immediately.
            'unsubscribed' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('company_id', $companyId)],
        ]);

        if ($resp = BranchGuard::check($request, creating: false)) {
            return $resp;
        }

        if (array_key_exists('unsubscribed', $validated)) {
            $validated['unsubscribed_at'] = $validated['unsubscribed'] ? now() : null;
            if ($validated['unsubscribed']) {
                $validated['marketing_opt_in'] = false;
            }
            unset($validated['unsubscribed']);
        }

        DB::transaction(function () use ($contact, $validated, $oldValues) {
            $contact->update($validated);
            $this->logAudit('updated', $contact, $oldValues);
        });

        return response()->json([
            'message' => __('Contact updated successfully.'),
            'data' => $contact->fresh(['source:id,name', 'lifeStage:id,name', 'assignee:id,name']),
        ]);
    }

    public function destroy(Request $request, CrmContact $contact): JsonResponse
    {
        // Permanent deletion is a separate grant from everyday lead
        // management — it destroys PII and cannot be undone. The grant
        // check runs first: it is contact-independent, so a uniform 403
        // leaks nothing about which ids exist.
        abort_unless($request->user()?->hasPermission('crm.contacts.delete'), 403);

        $this->authorizeContactVisible($contact);

        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        // A contact with history keeps it: deleting would cascade away
        // follow-ups, proposals and campaign records. Deactivate instead —
        // or anonymize through the privacy workflow.
        $history = collect([
            'follow-ups' => $contact->followups()->exists(),
            'proposals' => $contact->proposals()->exists(),
            'campaign records' => \Modules\Crm\Models\CrmCampaignLog::withoutGlobalScopes()
                ->where('contact_id', $contact->id)->exists(),
            'a linked customer' => (bool) $contact->customer_id,
            'a linked supplier' => (bool) $contact->supplier_id,
        ])->filter()->keys();

        if ($history->isNotEmpty()) {
            return response()->json([
                'message' => __('This contact has :items — it cannot be deleted. Set it inactive instead.', [
                    'items' => $history->implode(', '),
                ]),
            ], 422);
        }

        DB::transaction(function () use ($contact, $request) {
            $this->logAudit('deleted', $contact, null, $request->reason);
            $contact->delete();
        });

        return response()->json(['message' => __('Contact deleted successfully.')]);
    }

    public function convert(Request $request, CrmContact $contact, LeadConversionService $conversion): JsonResponse
    {
        $this->authorizeContactVisible($contact);

        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'customer_id' => ['nullable', Rule::exists('customers', 'id')->where('company_id', $companyId)],
        ]);

        // The customer must also sit inside the user's branch scope.
        if (! empty($validated['customer_id'])) {
            abort_unless(
                \App\Models\POSbot\Customer::whereKey($validated['customer_id'])->exists(),
                422,
                'Customer is not accessible in your assigned branches'
            );
        }

        try {
            $converted = DB::transaction(function () use ($conversion, $contact, $validated) {
                $converted = $conversion->convert($contact, $validated['customer_id'] ?? null);
                $this->logAudit('converted', $contact);

                return $converted;
            });
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => __('Lead converted to customer successfully.'),
            'data' => $converted->load('customer:id,name,code'),
        ]);
    }

    public function assign(Request $request, CrmContact $contact): JsonResponse
    {
        $this->authorizeContactVisible($contact);

        $validated = $request->validate([
            'assigned_to' => ['required', \App\Support\TenantRule::companyUser()],
        ]);

        $oldValues = $contact->getAttributes();

        DB::transaction(function () use ($contact, $validated, $oldValues) {
            $contact->update($validated);
            $this->logAudit('assigned', $contact, $oldValues);
        });

        return response()->json([
            'message' => __('Contact assigned successfully.'),
            'data' => $contact->fresh('assignee:id,name'),
        ]);
    }

    /**
     * crm.view without crm.view_all is the "assigned-only" tier — the
     * user sees contacts they created or that are assigned to them.
     * Managers hold crm.view_all (crm.manage covers it via expansion).
     */
    private function scopeAssignedOnly($query): void
    {
        $user = Auth::user();
        if ($user?->hasPermission('crm.view_all')) {
            return;
        }

        if (! $user) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function ($q) use ($user) {
            $q->where('crm_leads_and_customers.assigned_to', $user->id)
                ->orWhere('crm_leads_and_customers.created_by', $user->id);
        });
    }

    private function authorizeContactVisible(CrmContact $contact): void
    {
        $user = Auth::user();

        abort_unless(
            $user && (
                $user->hasPermission('crm.view_all')
                || $contact->assigned_to === $user->id
                || $contact->created_by === $user->id
            ),
            404
        );
    }

    private function logAudit(string $action, CrmContact $contact, ?array $oldValues = null, ?string $reason = null): void
    {
        AuditLog::create([
            'company_id' => $contact->company_id ?? session('current_company_id'),
            'branch_id' => $contact->branch_id, // NULL stays NULL (company-level subject)
            'user_id' => Auth::id(),
            'module' => 'crm_contact',
            'action' => $action,
            'subject_type' => 'CrmContact',
            'subject_id' => $contact->id,
            'subject_name' => $contact->display_name,
            'description' => "CRM contact {$contact->display_name} {$action}"
                .($reason ? " — reason: {$reason}" : ''),
            'old_values' => $oldValues,
            'new_values' => $contact->fresh()->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
