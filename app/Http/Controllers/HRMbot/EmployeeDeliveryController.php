<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;

use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Delivery;
use App\Models\HRMbot\DeliveryTracking;
use App\Models\HRMbot\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EmployeeDeliveryController extends Controller
{
    private function getEmployee(): ?Employee
    {
        $employee = Employee::withoutGlobalScope('branch')->where('user_id', Auth::id())->first();

        // Inactive (terminated) employees lose ALL portal access even while
        // their user account stays active.
        if ($employee && $employee->status !== 'active') {
            abort(403, 'Your employee account is inactive.');
        }

        return $employee;
    }

    public function index(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $deliveries = Delivery::withoutGlobalScope('branch')->where('employee_id', $employee->id)
            ->with(['approver:id,name'])
            ->orderBy('id', 'desc')
            ->paginate(min(max((int) $request->input('per_page', 50), 1), 200));

        return response()->json($deliveries);
    }

    public function show($id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $delivery = Delivery::withoutGlobalScope('branch')->where('employee_id', $employee->id)
            ->where('id', $id)
            ->with(['approver:id,name', 'trackings.changer:id,name'])
            ->first();

        if (!$delivery) {
            return response()->json(['message' => 'Delivery not found.'], 404);
        }

        return response()->json(['data' => $delivery]);
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'pickup_location' => ['required', 'string', 'max:255'],
            'pickup_contact_name' => ['nullable', 'string', 'max:255'],
            'pickup_contact_phone' => ['nullable', 'string', 'max:50'],
            'delivery_location' => ['required', 'string', 'max:255'],
            'delivery_contact_name' => ['nullable', 'string', 'max:255'],
            'delivery_contact_phone' => ['nullable', 'string', 'max:50'],
            'priority' => ['nullable', Rule::in(['low', 'medium', 'high'])],
            // Backfill a few days is legitimate; distant-past dates are not.
            'requested_date' => ['required', 'date', 'after_or_equal:' . now()->subDays(7)->toDateString()],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'cost_currency' => ['nullable', 'string', ...\App\Support\TenantRule::currencyCode()],
            'invoice_number' => ['nullable', 'string', 'max:255'],
            'invoice_total' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'requested_by' => ['nullable', 'string', 'max:255'],
            // Signature is a canvas data-URL — nothing else belongs here.
            'signature' => ['nullable', 'string', 'max:200000', 'starts_with:data:image/'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $delivery = DB::transaction(function () use ($validated, $employee) {
            $delivery = Delivery::create([
                'employee_id' => $employee->id,
                'branch_id' => $employee->branch_id,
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

            $this->logAudit('created', $delivery, null, $delivery->fresh()->getAttributes());

            return $delivery;
        });

        $delivery->load(['approver', 'trackings.changer']);

        return response()->json([
            'message' => 'Delivery request created successfully',
            'data' => $delivery,
        ], 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $delivery = Delivery::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$delivery) {
            return response()->json(['message' => 'Delivery not found.'], 404);
        }

        if (!in_array($delivery->status, ['draft', 'rejected'])) {
            return response()->json([
                'message' => 'Only draft or rejected deliveries can be edited.',
            ], 403);
        }

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'pickup_location' => ['required', 'string', 'max:255'],
            'pickup_contact_name' => ['nullable', 'string', 'max:255'],
            'pickup_contact_phone' => ['nullable', 'string', 'max:50'],
            'delivery_location' => ['required', 'string', 'max:255'],
            'delivery_contact_name' => ['nullable', 'string', 'max:255'],
            'delivery_contact_phone' => ['nullable', 'string', 'max:50'],
            'priority' => ['nullable', Rule::in(['low', 'medium', 'high'])],
            'requested_date' => ['required', 'date', 'after_or_equal:' . now()->subDays(7)->toDateString()],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'cost_currency' => ['nullable', 'string', ...\App\Support\TenantRule::currencyCode($delivery->cost_currency)],
            'invoice_number' => ['nullable', 'string', 'max:255'],
            'invoice_total' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'requested_by' => ['nullable', 'string', 'max:255'],
            'signature' => ['nullable', 'string', 'max:200000', 'starts_with:data:image/'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $delivery->getAttributes();

        DB::transaction(function () use ($delivery, $validated, $oldValues) {
            $delivery->update([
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

        $delivery->load(['approver', 'trackings.changer']);

        return response()->json([
            'message' => 'Delivery request updated successfully',
            'data' => $delivery->fresh(),
        ]);
    }

    public function submitForApproval($id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $delivery = Delivery::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$delivery) {
            return response()->json(['message' => 'Delivery not found.'], 404);
        }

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

        $delivery->load(['approver', 'trackings.changer']);

        return response()->json([
            'message' => 'Delivery request submitted for approval',
            'data' => $delivery->fresh(),
        ]);
    }

    public function cancel(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $delivery = Delivery::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$delivery) {
            return response()->json(['message' => 'Delivery not found.'], 404);
        }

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
                'notes' => $validated['cancellation_reason'] ?? 'Delivery cancelled by employee',
                'changed_by' => Auth::id(),
                'changed_at' => now(),
            ]);

            $this->logAudit('updated', $delivery, $oldValues, $delivery->fresh()->getAttributes(), null, 'Cancelled delivery request');
        });

        $delivery->load(['approver', 'trackings.changer']);

        return response()->json([
            'message' => 'Delivery cancelled',
            'data' => $delivery->fresh(),
        ]);
    }

    public function destroy($id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $delivery = Delivery::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$delivery) {
            return response()->json(['message' => 'Delivery not found.'], 404);
        }

        if (!in_array($delivery->status, ['draft', 'rejected', 'cancelled'])) {
            return response()->json([
                'message' => 'Only draft, rejected, or cancelled deliveries can be deleted.',
            ], 403);
        }

        $oldValues = $delivery->getAttributes();
        $deliveryName = $delivery->title ?? "delivery #{$delivery->id}";

        DB::transaction(function () use ($delivery, $oldValues, $deliveryName) {
            $delivery->delete();

            $this->logAudit('deleted', null, $oldValues, null, $deliveryName);
        });

        return response()->json(['message' => 'Delivery request deleted successfully']);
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
            default => "{$action} delivery \"{$name}\"",
        };
    }
}
