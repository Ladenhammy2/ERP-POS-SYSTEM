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
            ['name' => 'delivery_number', 'label' => 'Delivery #', 'accessor' => fn($row) => $row->delivery_number],
            ['name' => 'employee', 'label' => 'Employee', 'accessor' => fn($row) => $row->employee ? trim($row->employee->first_name . ' ' . $row->employee->last_name) : null],
            ['name' => 'title', 'label' => 'Title', 'accessor' => fn($row) => $row->title],
            ['name' => 'customer', 'label' => 'Customer', 'accessor' => fn($row) => $row->delivery_contact_name],
            ['name' => 'pickup_location', 'label' => 'Pickup', 'accessor' => fn($row) => $row->pickup_location],
            ['name' => 'delivery_location', 'label' => 'Delivery Location', 'accessor' => fn($row) => $row->delivery_location],
            ['name' => 'priority', 'label' => 'Priority', 'accessor' => fn($row) => $row->priority],
            ['name' => 'cost', 'label' => 'Cost', 'accessor' => fn($row) => trim(($row->cost ?? '') . ' ' . ($row->cost_currency ?? ''))],
            ['name' => 'status', 'label' => 'Status', 'accessor' => fn($row) => $row->status],
            ['name' => 'requested_date', 'label' => 'Requested Date', 'accessor' => fn($row) => $row->requested_date],
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'pickup_location' => ['required', 'string', 'max:255'],
            'pickup_contact_name' => ['nullable', 'string', 'max:255'],
            'pickup_contact_phone' => ['nullable', 'string', 'max:50'],
            'delivery_location' => ['required', 'string', 'max:255'],
            'delivery_contact_name' => ['nullable', 'string', 'max:255'],
            'delivery_contact_phone' => ['nullable', 'string', 'max:50'],
            'priority' => ['nullable', Rule::in(['low', 'medium', 'high'])],
            'requested_date' => ['required', 'date'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'cost_currency' => ['nullable', 'string', ...\App\Support\TenantRule::currencyCode()],
            'invoice_number' => ['nullable', 'string', 'max:255'],
            'invoice_total' => ['nullable', 'numeric', 'min:0'],
            'requested_by' => ['nullable', 'string', 'max:255'],
            'signature' => ['nullable', 'string', 'max:200000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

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
                'delivery_location' => $validated['delivery_location'],
                'delivery_contact_name' => $validated['delivery_contact_name'] ?? null,
                'delivery_contact_phone' => $validated['delivery_contact_phone'] ?? null,
                'priority' => $validated['priority'] ?? 'medium',
                'requested_date' => $validated['requested_date'],
                'cost' => $validated['cost'] ?? null,
                'cost_currency' => $validated['cost_currency'] ?? null,
                'invoice_number' => $validated['invoice_number'] ?? null,
                'invoice_total' => $validated['invoice_total'] ?? null,
                'requested_by' => $validated['requested_by'] ?? Auth::user()?->name,
                'signature' => $validated['signature'] ?? null,
                'notes' => $validated['notes'] ?? null,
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
            'message' => 'Delivery created successfully',
            'data' => $delivery,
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
                'message' => 'Only draft or rejected deliveries can be edited.',
            ], 403);
        }

        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'pickup_location' => ['required', 'string', 'max:255'],
            'pickup_contact_name' => ['nullable', 'string', 'max:255'],
            'pickup_contact_phone' => ['nullable', 'string', 'max:50'],
            'delivery_location' => ['required', 'string', 'max:255'],
            'delivery_contact_name' => ['nullable', 'string', 'max:255'],
            'delivery_contact_phone' => ['nullable', 'string', 'max:50'],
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

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $validated, $oldValues) {
            $delivery->update([
                'employee_id' => $validated['employee_id'],
                'title' => $validated['title'] ?? null,
                'description' => $validated['description'] ?? null,
                'pickup_location' => $validated['pickup_location'],
                'pickup_contact_name' => $validated['pickup_contact_name'] ?? null,
                'pickup_contact_phone' => $validated['pickup_contact_phone'] ?? null,
                'delivery_location' => $validated['delivery_location'],
                'delivery_contact_name' => $validated['delivery_contact_name'] ?? null,
                'delivery_contact_phone' => $validated['delivery_contact_phone'] ?? null,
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
            'message' => 'Delivery updated successfully',
            'data' => $delivery->fresh(),
        ]);
    }

    public function destroy(Delivery $delivery): JsonResponse
    {
        if (!in_array($delivery->status, ['draft', 'rejected', 'cancelled'])) {
            return response()->json([
                'message' => 'Only draft, rejected, or cancelled deliveries can be deleted.',
            ], 403);
        }

        $oldValues = $delivery->getAttributes();
        $deliveryTitle = $delivery->title ?? $delivery->pickup_location ?? null;

        DB::transaction(function () use ($delivery, $oldValues, $deliveryTitle) {
            $delivery->delete();

            $this->logAudit('deleted', null, $oldValues, null, $deliveryTitle);
        });

        return response()->json(['message' => 'Delivery deleted successfully']);
    }

    public function submitForApproval(Delivery $delivery): JsonResponse
    {
        if (!in_array($delivery->status, ['draft', 'rejected'])) {
            return response()->json([
                'message' => 'Only draft or rejected deliveries can be submitted for approval.',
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

            $this->logAudit('updated', $delivery, $oldValues, $delivery->fresh()->getAttributes(), null, 'Submitted delivery for approval');
        });

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => 'Delivery request submitted for approval',
            'data' => $delivery->fresh(),
        ]);
    }

    public function approve(Request $request, Delivery $delivery): JsonResponse
    {
        if ($delivery->status !== 'pending_approval') {
            return response()->json([
                'message' => 'Only deliveries pending approval can be approved.',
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

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => 'Delivery approved successfully',
            'data' => $delivery->fresh(),
        ]);
    }

    public function reject(Request $request, Delivery $delivery): JsonResponse
    {
        if ($delivery->status !== 'pending_approval') {
            return response()->json([
                'message' => 'Only deliveries pending approval can be rejected.',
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

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => 'Delivery rejected',
            'data' => $delivery->fresh(),
        ]);
    }

    public function dispatch(Request $request, Delivery $delivery): JsonResponse
    {
        if ($delivery->status !== 'approved') {
            return response()->json([
                'message' => 'Only approved deliveries can be dispatched.',
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $validated, $oldValues) {
            $delivery->update([
                'status' => 'out_for_delivery',
                'dispatched_at' => now(),
            ]);

            DeliveryTracking::create([
                'delivery_id' => $delivery->id,
                'branch_id' => $delivery->branch_id,
                'status' => 'out_for_delivery',
                'notes' => $validated['notes'] ?? 'Dispatched — out for delivery',
                'changed_by' => Auth::id(),
                'changed_at' => now(),
            ]);

            $this->logAudit('updated', $delivery, $oldValues, $delivery->fresh()->getAttributes(), null, 'Dispatched delivery — out for delivery');
        });

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => 'Delivery dispatched successfully',
            'data' => $delivery->fresh(),
        ]);
    }

    public function markDelivered(Request $request, Delivery $delivery): JsonResponse
    {
        if ($delivery->status !== 'out_for_delivery') {
            return response()->json([
                'message' => 'Only deliveries that are out for delivery can be marked as delivered.',
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $validated, $oldValues) {
            $delivery->update([
                'status' => 'delivered',
                'delivered_at' => now(),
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

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => 'Delivery marked as delivered',
            'data' => $delivery->fresh(),
        ]);
    }

    public function complete(Request $request, Delivery $delivery): JsonResponse
    {
        if ($delivery->status !== 'delivered') {
            return response()->json([
                'message' => 'Only delivered deliveries can be completed.',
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

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => 'Delivery completed successfully',
            'data' => $delivery->fresh(),
        ]);
    }

    public function cancel(Request $request, Delivery $delivery): JsonResponse
    {
        if (in_array($delivery->status, ['delivered', 'completed', 'cancelled'])) {
            return response()->json([
                'message' => 'Cannot cancel a delivered, completed, or already cancelled delivery.',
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

        $delivery->load(['employee.department', 'approver', 'trackings.changer']);

        return response()->json([
            'message' => 'Delivery cancelled',
            'data' => $delivery->fresh(),
        ]);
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
