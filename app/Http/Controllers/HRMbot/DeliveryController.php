<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\Delivery;
use App\Models\HRMbot\DeliveryTracking;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Employee;
use App\Support\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Support\TableParams;

class DeliveryController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = Delivery::with(['employee.department', 'approver'])
            ->select('deliveries.*')
            ->leftJoin('employees', 'employees.id', '=', 'deliveries.employee_id');

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $nameExpression = DB::getDriverName() === 'sqlite'
                ? "employees.first_name || ' ' || employees.last_name"
                : "CONCAT(employees.first_name, ' ', employees.last_name)";

            $query->where(function ($q) use ($search, $nameExpression) {
                $q->where('deliveries.delivery_number', 'like', "%{$search}%")
                    ->orWhere('deliveries.title', 'like', "%{$search}%")
                    ->orWhere('deliveries.pickup_location', 'like', "%{$search}%")
                    ->orWhere('deliveries.delivery_location', 'like', "%{$search}%")
                    ->orWhere('deliveries.delivery_contact_name', 'like', "%{$search}%")
                    ->orWhere('deliveries.delivery_contact_phone', 'like', "%{$search}%")
                    ->orWhere('deliveries.invoice_number', 'like', "%{$search}%")
                    ->orWhere('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhereRaw("{$nameExpression} LIKE ?", ["%{$search}%"]);
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('deliveries.employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('from')) {
            $query->where('deliveries.requested_date', '>=', $request->from);
        }

        if ($request->filled('to')) {
            $query->where('deliveries.requested_date', '<=', $request->to);
        }

        $statusCounts = (clone $query)
            ->select('deliveries.status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('deliveries.status')
            ->pluck('aggregate', 'status')
            ->toArray();

        if ($request->filled('status')) {
            $statuses = array_filter(explode(',', (string) $request->input('status')));
            count($statuses) > 1
                ? $query->whereIn('deliveries.status', $statuses)
                : $query->where('deliveries.status', $statuses[0] ?? '');
        }

        $this->applySort($query, $request, [
            'delivery_number' => 'deliveries.delivery_number',
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'title' => 'deliveries.title',
            'delivery_contact_name' => 'deliveries.delivery_contact_name',
            'priority' => 'deliveries.priority',
            'cost' => 'deliveries.cost',
            'status' => 'deliveries.status',
            'requested_date' => 'deliveries.requested_date',
        ], 'deliveries.id', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'deliveries', 'Deliveries')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);
        $paginator = $query->paginate($perPage);

        return response()->json($paginator->toArray() + ['status_counts' => $statusCounts]);
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'delivery_number', 'label' => __('Delivery #'), 'accessor' => fn($row) => $row->delivery_number],
            ['name' => 'employee', 'label' => __('Employee'), 'accessor' => fn($row) => $row->employee ? trim($row->employee->first_name . ' ' . $row->employee->last_name) : null],
            ['name' => 'title', 'label' => __('Title'), 'accessor' => fn($row) => $row->title],
            ['name' => 'customer', 'label' => __('Customer'), 'accessor' => fn($row) => $row->delivery_contact_name],
            ['name' => 'pickup_location', 'label' => __('Pickup'), 'accessor' => fn($row) => $row->pickup_location],
            ['name' => 'delivery_location', 'label' => __('Delivery Location'), 'accessor' => fn($row) => $row->delivery_location],
            ['name' => 'priority', 'label' => __('Priority'), 'accessor' => fn($row) => $row->priority],
            ['name' => 'cost', 'label' => __('Cost'), 'accessor' => fn($row) => trim(($row->cost ?? '') . ' ' . ($row->cost_currency ?? ''))],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn($row) => $row->status],
            ['name' => 'requested_date', 'label' => __('Requested Date'), 'accessor' => fn($row) => $row->requested_date],
        ];
    }

    /** The delivery form's live field rules — single source for store + schema. */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'pickup_location' => ['required', 'string', 'max:255'],
            'pickup_contact_name' => ['nullable', 'string', 'max:255'],
            'pickup_contact_phone' => ['nullable', 'string', 'max:50'],
            'pickup_landmark' => ['nullable', 'string', 'max:255'],
            'delivery_location' => ['required', 'string', 'max:255'],
            'delivery_contact_name' => ['nullable', 'string', 'max:255'],
            'delivery_contact_phone' => ['nullable', 'string', 'max:50'],
            'delivery_landmark' => ['nullable', 'string', 'max:255'],
            'priority' => ['nullable', Rule::in(['low', 'medium', 'high'])],
            'requested_date' => ['required', 'date'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'cost_currency' => ['nullable', 'string', ...\App\Support\TenantRule::currencyCode()],
            'invoice_number' => ['nullable', 'string', 'max:255'],
            'invoice_total' => ['nullable', 'numeric', 'min:0'],
            'requested_by' => ['nullable', 'string', 'max:255'],
            'signature' => ['nullable', 'string', 'max:200000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'client_request_id' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());

        // Retried save? Replay the row the first attempt already created.
        if (! empty($validated['client_request_id'])) {
            $existing = Delivery::where('client_request_id', $validated['client_request_id'])->first();
            if ($existing) {
                return response()->json([
                    'message' => __('Delivery already created'),
                    'data' => $existing->load(['employee.department', 'approver', 'trackings.changer']),
                    'idempotent_replay' => true,
                ]);
            }
        }

        // User text is data, not markup — sanitise before it ever renders.
        $validated['description'] = \App\Services\HtmlSanitizer::clean($validated['description'] ?? null);
        $validated['notes'] = \App\Services\HtmlSanitizer::clean($validated['notes'] ?? null);
        $validated['pickup_landmark'] = \App\Services\HtmlSanitizer::clean($validated['pickup_landmark'] ?? null);
        $validated['delivery_landmark'] = \App\Services\HtmlSanitizer::clean($validated['delivery_landmark'] ?? null);

        $policy = \App\Services\HRMbot\DeliveryPolicy::for(\App\Models\Company::find((int) session('current_company_id')));

        // No-go areas refuse outright — a warning is not enough for
        // security-flagged zones.
        $noGo = \App\Services\HRMbot\DeliveryPolicy::noGoArea($policy, $validated['pickup_location'])
            ?? \App\Services\HRMbot\DeliveryPolicy::noGoArea($policy, $validated['delivery_location']);
        if ($noGo) {
            return response()->json([
                'message' => __('Delivery refused — \':p1\' is a no-go area', ['p1' => $noGo['area']]) . ($noGo['reason'] ? " ({$noGo['reason']})" : '') . '.',
            ], 422);
        }

        $blocked = \App\Services\HRMbot\DeliveryPolicy::blockedArea($policy, $validated['pickup_location'])
            ?? \App\Services\HRMbot\DeliveryPolicy::blockedArea($policy, $validated['delivery_location']);

        // Employee-owned row — the delivery lives at the employee's
        // branch, not the actor's session pin.
        $employeeBranch = Employee::withoutGlobalScopes()->whereKey($validated['employee_id'])->value('branch_id');

        $delivery = DB::transaction(function () use ($validated, $employeeBranch) {
            $delivery = Delivery::create([
                'employee_id' => $validated['employee_id'],
                'branch_id' => $employeeBranch,
                'title' => $validated['title'] ?? null,
                'description' => $validated['description'] ?? null,
                'pickup_location' => $validated['pickup_location'],
                'pickup_contact_name' => $validated['pickup_contact_name'] ?? null,
                'pickup_contact_phone' => $validated['pickup_contact_phone'] ?? null,
                'pickup_landmark' => $validated['pickup_landmark'] ?? null,
                'delivery_location' => $validated['delivery_location'],
                'delivery_contact_name' => $validated['delivery_contact_name'] ?? null,
                'delivery_contact_phone' => $validated['delivery_contact_phone'] ?? null,
                'delivery_landmark' => $validated['delivery_landmark'] ?? null,
                'priority' => $validated['priority'] ?? 'medium',
                'requested_date' => $validated['requested_date'],
                'cost' => $validated['cost'] ?? null,
                'cost_currency' => $validated['cost_currency'] ?? null,
                'invoice_number' => $validated['invoice_number'] ?? null,
                'invoice_total' => $validated['invoice_total'] ?? null,
                'requested_by' => $validated['requested_by'] ?? Auth::user()?->name,
                'signature' => $validated['signature'] ?? null,
                'notes' => $validated['notes'],
                'client_request_id' => $validated['client_request_id'] ?? null,
                'status' => 'draft',
            ]);

            DeliveryTracking::create([
                'delivery_id' => $delivery->id,
                'branch_id' => $delivery->branch_id,
                'status' => 'draft',
                'notes' => 'Delivery request created',
                'changed_by' => Auth::id(),
                'changed_at' => now(),
            ]);

            $this->logAudit('created', $delivery, null, $delivery->getAttributes());

            return $delivery;
        });

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => __('Delivery created successfully') . ($blocked ? " — WARNING: area '{$blocked['area']}' is flagged as disrupted by dispatch" . ($blocked['reason'] ? " ({$blocked['reason']})" : '') : ''),
            'data' => $delivery,
            'blocked_area' => $blocked['area'] ?? null,
            'blocked_reason' => $blocked['reason'] ?? null,
        ], 201);
    }

    public function show(Delivery $delivery): JsonResponse
    {
        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        $this->logAudit('viewed', $delivery);

        return response()->json(['data' => $delivery]);
    }

    public function update(Request $request, Delivery $delivery): JsonResponse
    {
        if (!in_array($delivery->status, ['draft', 'rejected'])) {
            return response()->json([
                'message' => __('Only draft or rejected deliveries can be edited.'),
            ], 403);
        }

        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'pickup_location' => ['required', 'string', 'max:255'],
            'pickup_contact_name' => ['nullable', 'string', 'max:255'],
            'pickup_contact_phone' => ['nullable', 'string', 'max:50'],
            'pickup_landmark' => ['nullable', 'string', 'max:255'],
            'delivery_location' => ['required', 'string', 'max:255'],
            'delivery_contact_name' => ['nullable', 'string', 'max:255'],
            'delivery_contact_phone' => ['nullable', 'string', 'max:50'],
            'delivery_landmark' => ['nullable', 'string', 'max:255'],
            'priority' => ['nullable', Rule::in(['low', 'medium', 'high'])],
            'requested_date' => ['required', 'date'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'cost_currency' => ['nullable', 'string', ...\App\Support\TenantRule::currencyCode($delivery->cost_currency)],
            'invoice_number' => ['nullable', 'string', 'max:255'],
            'invoice_total' => ['nullable', 'numeric', 'min:0'],
            'requested_by' => ['nullable', 'string', 'max:255'],
            'signature' => ['nullable', 'string', 'max:200000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        // User text is data, not markup.
        $validated['description'] = \App\Services\HtmlSanitizer::clean($validated['description'] ?? null);
        $validated['notes'] = \App\Services\HtmlSanitizer::clean($validated['notes'] ?? null);
        $validated['pickup_landmark'] = \App\Services\HtmlSanitizer::clean($validated['pickup_landmark'] ?? null);
        $validated['delivery_landmark'] = \App\Services\HtmlSanitizer::clean($validated['delivery_landmark'] ?? null);

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $validated, $oldValues) {
            $delivery->update([
                'employee_id' => $validated['employee_id'],
                'title' => $validated['title'] ?? null,
                'description' => $validated['description'] ?? null,
                'pickup_location' => $validated['pickup_location'],
                'pickup_contact_name' => $validated['pickup_contact_name'] ?? null,
                'pickup_contact_phone' => $validated['pickup_contact_phone'] ?? null,
                'pickup_landmark' => $validated['pickup_landmark'] ?? null,
                'delivery_location' => $validated['delivery_location'],
                'delivery_contact_name' => $validated['delivery_contact_name'] ?? null,
                'delivery_contact_phone' => $validated['delivery_contact_phone'] ?? null,
                'delivery_landmark' => $validated['delivery_landmark'] ?? null,
                'priority' => $validated['priority'] ?? 'medium',
                'requested_date' => $validated['requested_date'],
                'cost' => $validated['cost'] ?? null,
                'cost_currency' => $validated['cost_currency'] ?? null,
                'invoice_number' => $validated['invoice_number'] ?? null,
                'invoice_total' => $validated['invoice_total'] ?? null,
                'requested_by' => $validated['requested_by'] ?? $delivery->requested_by ?? Auth::user()?->name,
                'signature' => $validated['signature'] ?? $delivery->signature,
                'notes' => $validated['notes'] ?? null,
            ]);

            $this->logAudit('updated', $delivery, $oldValues, $delivery->fresh()->getAttributes());
        });

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => __('Delivery updated successfully'),
            'data' => $delivery->fresh(),
        ]);
    }

    public function destroy(Delivery $delivery): JsonResponse
    {
        if (!in_array($delivery->status, ['draft', 'rejected', 'cancelled'])) {
            return response()->json([
                'message' => __('Only draft, rejected, or cancelled deliveries can be deleted.'),
            ], 403);
        }

        $oldValues = $delivery->getAttributes();
        $deliveryTitle = $delivery->title ?? $delivery->pickup_location ?? null;

        DB::transaction(function () use ($delivery, $oldValues, $deliveryTitle) {
            $delivery->delete();

            $this->logAudit('deleted', null, $oldValues, null, $deliveryTitle);
        });

        return response()->json(['message' => __('Delivery deleted successfully')]);
    }

    public function submitForApproval(Delivery $delivery): JsonResponse
    {
        if (!in_array($delivery->status, ['draft', 'rejected'])) {
            return response()->json([
                'message' => __('Only draft or rejected deliveries can be submitted for approval.'),
            ], 403);
        }

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $oldValues) {
            $delivery->update([
                'status' => 'pending_approval',
                'rejection_reason' => null,
            ]);

            DeliveryTracking::create([
                'delivery_id' => $delivery->id,
                'branch_id' => $delivery->branch_id,
                'status' => 'pending_approval',
                'notes' => 'Submitted for approval',
                'changed_by' => Auth::id(),
                'changed_at' => now(),
            ]);

            $this->notifyReviewers($delivery->fresh('employee.user'));

            $this->logAudit('updated', $delivery, $oldValues, $delivery->fresh()->getAttributes(), null, 'Submitted delivery for approval');
        });

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => __('Delivery request submitted for approval'),
            'data' => $delivery->fresh(),
        ]);
    }

    public function approve(Request $request, Delivery $delivery): JsonResponse
    {
        if ($error = $this->selfDecisionError($delivery)) {
            return $error;
        }
        if ($delivery->status !== 'pending_approval') {
            return response()->json([
                'message' => __('Only deliveries pending approval can be approved.'),
            ], 403);
        }

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $oldValues) {
            $delivery->update([
                'status' => 'approved',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);

            DeliveryTracking::create([
                'delivery_id' => $delivery->id,
                'branch_id' => $delivery->branch_id,
                'status' => 'approved',
                'notes' => 'Delivery approved',
                'changed_by' => Auth::id(),
                'changed_at' => now(),
            ]);

            $this->logAudit('approved', $delivery, $oldValues, $delivery->fresh()->getAttributes());
        });

        $this->notifyEmployee($delivery->fresh('employee.user'), 'approved');

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => __('Delivery approved successfully'),
            'data' => $delivery->fresh(),
        ]);
    }

    public function reject(Request $request, Delivery $delivery): JsonResponse
    {
        if ($error = $this->selfDecisionError($delivery)) {
            return $error;
        }
        if ($delivery->status !== 'pending_approval') {
            return response()->json([
                'message' => __('Only deliveries pending approval can be rejected.'),
            ], 403);
        }

        $validated = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $validated, $oldValues) {
            $delivery->update([
                'status' => 'rejected',
                'rejection_reason' => $validated['rejection_reason'] ?? null,
            ]);

            DeliveryTracking::create([
                'delivery_id' => $delivery->id,
                'branch_id' => $delivery->branch_id,
                'status' => 'rejected',
                'notes' => $validated['rejection_reason'] ?? 'Delivery rejected',
                'changed_by' => Auth::id(),
                'changed_at' => now(),
            ]);

            $this->logAudit('rejected', $delivery, $oldValues, $delivery->fresh()->getAttributes());
        });

        $this->notifyEmployee($delivery->fresh('employee.user'), 'rejected', $validated['rejection_reason'] ?? null);

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => __('Delivery rejected'),
            'data' => $delivery->fresh(),
        ]);
    }

    public function dispatch(Request $request, Delivery $delivery): JsonResponse
    {
        if ($delivery->status !== 'approved') {
            return response()->json([
                'message' => __('Only approved deliveries can be dispatched.'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
            'seal_number' => ['nullable', 'string', 'max:64'],
        ]);

        // Phone confirmation before dispatch — policy-gated; informal
        // addresses fail deliveries, so the recipient call comes first.
        $policy = \App\Services\HRMbot\DeliveryPolicy::for(\App\Models\Company::find((int) session('current_company_id')));
        if (($policy['require_phone_confirmation'] ?? false) && empty($delivery->contact_confirmed_at)) {
            return response()->json([
                'message' => __('Dispatch requires a recorded contact confirmation — call the recipient first, then confirm via confirm-contact.'),
            ], 422);
        }

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $validated, $oldValues) {
            $delivery->update([
                'status' => 'out_for_delivery',
                'dispatched_at' => now(),
                'seal_number' => $validated['seal_number'] ?? $delivery->seal_number,
            ]);

            DeliveryTracking::create([
                'delivery_id' => $delivery->id,
                'branch_id' => $delivery->branch_id,
                'status' => 'out_for_delivery',
                'notes' => ($validated['notes'] ?? 'Dispatched — out for delivery')
                    . (! empty($validated['seal_number']) ? " — seal {$validated['seal_number']}" : ''),
                'changed_by' => Auth::id(),
                'changed_at' => now(),
            ]);

            $this->logAudit('updated', $delivery, $oldValues, $delivery->fresh()->getAttributes(), null, 'Dispatched delivery — out for delivery');
        });

        $this->notifyEmployee($delivery->fresh('employee.user'), 'dispatched');

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => __('Delivery dispatched successfully'),
            'data' => $delivery->fresh(),
        ]);
    }

    /** Staff records that the recipient was reached by phone pre-dispatch. */
    public function confirmContact(Request $request, Delivery $delivery): JsonResponse
    {
        if ($delivery->status !== 'approved') {
            return response()->json([
                'message' => __('Contact confirmation applies to approved deliveries awaiting dispatch.'),
            ], 403);
        }
        $request->validate(['notes' => ['nullable', 'string', 'max:2000']]);
        if ($delivery->contact_confirmed_at) {
            return response()->json([
                'message' => __('Contact already confirmed'),
                'data' => $delivery,
                'idempotent_replay' => true,
            ]);
        }

        $oldValues = $delivery->getAttributes();
        DB::transaction(function () use ($delivery, $oldValues) {
            $delivery->update([
                'contact_confirmed_at' => now(),
                'contact_confirmed_by' => Auth::id(),
            ]);
            DeliveryTracking::create([
                'delivery_id' => $delivery->id,
                'branch_id' => $delivery->branch_id,
                'status' => $delivery->status,
                'notes' => 'Recipient contact confirmed by phone',
                'changed_by' => Auth::id(),
                'changed_at' => now(),
            ]);
            $this->logAudit('updated', $delivery, $oldValues, $delivery->fresh()->getAttributes(), null, 'Recipient contact confirmed');
        });

        return response()->json([
            'message' => __('Contact confirmation recorded'),
            'data' => $delivery->fresh(['employee.department', 'approver', 'trackings.changer']),
        ]);
    }

    public function markDelivered(Request $request, Delivery $delivery): JsonResponse
    {
        if ($delivery->status !== 'out_for_delivery') {
            return response()->json([
                'message' => __('Only deliveries that are out for delivery can be marked as delivered.'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
            'received_by' => ['nullable', 'string', 'max:255'],
        ]);

        // POD gate — Delivered requires proof: a stored signature image or
        // the recipient's name recorded by the fulfiller.
        $policy = \App\Services\HRMbot\DeliveryPolicy::for(\App\Models\Company::find((int) session('current_company_id')));
        $hasPod = ! empty($delivery->signature) || ! empty($validated['received_by']);
        if (($policy['pod_rule'] ?? 'signature_or_recipient') === 'signature_required' && empty($delivery->signature)) {
            $hasPod = false;
        }
        if (! $hasPod) {
            return response()->json([
                'message' => __("Delivered requires proof — capture a signature or record the recipient's name first."),
            ], 422);
        }

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $validated, $oldValues) {
            $delivery->update([
                'status' => 'delivered',
                'delivered_at' => now(),
                'received_by' => $validated['received_by'] ?? $delivery->received_by,
            ]);

            DeliveryTracking::create([
                'delivery_id' => $delivery->id,
                'branch_id' => $delivery->branch_id,
                'status' => 'delivered',
                'notes' => $validated['notes'] ?? 'Marked as delivered',
                'changed_by' => Auth::id(),
                'changed_at' => now(),
            ]);

            $this->logAudit('updated', $delivery, $oldValues, $delivery->fresh()->getAttributes(), null, 'Marked delivery as delivered');
        });

        $this->notifyEmployee($delivery->fresh('employee.user'), 'delivered');

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => __('Delivery marked as delivered'),
            'data' => $delivery->fresh(),
        ]);
    }

    public function complete(Request $request, Delivery $delivery): JsonResponse
    {
        if ($delivery->status !== 'delivered') {
            return response()->json([
                'message' => __('Only delivered deliveries can be completed.'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $validated, $oldValues) {
            $delivery->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            DeliveryTracking::create([
                'delivery_id' => $delivery->id,
                'branch_id' => $delivery->branch_id,
                'status' => 'completed',
                'notes' => $validated['notes'] ?? 'Delivery completed',
                'changed_by' => Auth::id(),
                'changed_at' => now(),
            ]);

            $this->logAudit('updated', $delivery, $oldValues, $delivery->fresh()->getAttributes(), null, 'Completed delivery');
        });

        $this->notifyEmployee($delivery->fresh('employee.user'), 'completed');

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => __('Delivery completed successfully'),
            'data' => $delivery->fresh(),
        ]);
    }

    public function cancel(Request $request, Delivery $delivery): JsonResponse
    {
        if (in_array($delivery->status, ['delivered', 'completed', 'cancelled'])) {
            return response()->json([
                'message' => __('Cannot cancel a delivered, completed, or already cancelled delivery.'),
            ], 403);
        }

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $validated, $oldValues) {
            $delivery->update([
                'status' => 'cancelled',
                'cancellation_reason' => $validated['cancellation_reason'] ?? null,
            ]);

            DeliveryTracking::create([
                'delivery_id' => $delivery->id,
                'branch_id' => $delivery->branch_id,
                'status' => 'cancelled',
                'notes' => $validated['cancellation_reason'] ?? 'Delivery cancelled by admin',
                'changed_by' => Auth::id(),
                'changed_at' => now(),
            ]);

            $this->logAudit('updated', $delivery, $oldValues, $delivery->fresh()->getAttributes(), null, 'Cancelled delivery');
        });

        $this->notifyEmployee($delivery->fresh('employee.user'), 'cancelled', $validated['cancellation_reason'] ?? null);

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => __('Delivery cancelled'),
            'data' => $delivery->fresh(),
        ]);
    }

    /**
     * SoD — the employee whose delivery this is can never approve or
     * reject it; the decision routes to a different delivery.approve
     * holder.
     */
    private function notifyEmployee(Delivery $delivery, string $kind, ?string $detail = null): void
    {
        $delivery->employee?->user?->notify(new \App\Notifications\DeliveryStatusNotification(
            $delivery->id, $delivery->delivery_number ?? (string) $delivery->id,
            $delivery->employee?->name ?? 'Employee', $kind, $detail, $delivery->company_id,
        ));
    }

    /** Every company user whose role carries delivery.approve, minus the actor. */
    private function notifyReviewers(Delivery $delivery): void
    {
        $roleCodes = \App\Models\Role::where('status', 'active')
            ->where(fn ($q) => $q->where('code', 'admin')
                ->orWhereHas('permissions', fn ($p) => $p->where('code', 'delivery.approve')->where('permissions.status', 'active')))
            ->pluck('code');
        if ($roleCodes->isEmpty()) {
            return;
        }
        \App\Models\User::whereIn('role', $roleCodes)
            ->whereHas('companies', fn ($q) => $q->where('companies.id', $delivery->company_id))
            ->where('id', '!=', Auth::id())
            ->each(fn ($u) => $u->notify(new \App\Notifications\DeliveryStatusNotification(
                $delivery->id, $delivery->delivery_number ?? (string) $delivery->id,
                $delivery->employee?->name ?? 'Employee', 'submitted', null, $delivery->company_id,
            )));
    }

    private function selfDecisionError(Delivery $delivery): ?JsonResponse
    {
        $delivery->loadMissing('employee');
        if ((int) ($delivery->employee?->user_id ?? 0) === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot approve or reject your own delivery request — it routes to another approver.'),
            ], 403);
        }
        return null;
    }

    public function tracking(Delivery $delivery): JsonResponse
    {
        $trackings = $delivery->trackings()->with('changer')->orderBy('changed_at')->get();

        return response()->json(['data' => $trackings]);
    }

    private function logAudit(string $action, ?Delivery $delivery, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $customDescription = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $delivery?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'delivery',
            'action' => $action,
            'subject_type' => 'Delivery',
            'subject_id' => $delivery?->id,
            'subject_name' => $subjectName ?? ($delivery?->title ?? $delivery?->pickup_location ?? null),
            'description' => $customDescription ?? $this->buildDescription($action, $delivery?->title ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $deliveryName): string
    {
        $name = $deliveryName ?? 'Unknown delivery';

        return match ($action) {
            'created' => "Created delivery \"{$name}\"",
            'updated' => "Updated delivery \"{$name}\"",
            'deleted' => "Deleted delivery \"{$name}\"",
            'viewed' => "Viewed delivery \"{$name}\"",
            'approved' => "Approved delivery \"{$name}\"",
            'rejected' => "Rejected delivery \"{$name}\"",
            default => "{$action} delivery \"{$name}\"",
        };
    }
}
