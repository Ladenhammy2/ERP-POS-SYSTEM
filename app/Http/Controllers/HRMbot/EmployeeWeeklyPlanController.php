<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;

use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Employee;
use App\Models\POSbot\Customer;
use App\Models\HRMbot\WeeklyPlan;
use App\Models\HRMbot\WeeklyPlanDay;
use App\Models\HRMbot\WeeklyPlanChangeLog;
use App\Services\HtmlSanitizer;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

class EmployeeWeeklyPlanController extends Controller
{
    private function getEmployee(): ?Employee
    {
        $employee = Employee::withoutGlobalScope('branch')->where('user_id', Auth::id())->first();

        // Inactive (terminated) employees lose ALL portal access even while
        // their user account stays active.
        if ($employee && $employee->status !== 'active') {
            abort(403, __('Your employee account is inactive.'));
        }

        return $employee;
    }

    /**
     * Minimal customer picker for weekly plans — api/customers/search is
     * gated to POS-facing permissions, but permissionless employees still
     * need to link planned work to a customer name. Returns id/name/code
     * only: no phone or other contact data leaves through this path.
     */
    public function customers(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        $customers = Customer::where('is_active', true)
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search) {
                $w->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            }))
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name', 'code']);

        return response()->json(['data' => $customers]);
    }

    public function customer(string $key): JsonResponse
    {
        $customer = Customer::where('is_active', true)
            ->where(fn ($q) => $q->where('id', $key)->orWhere('name', $key))
            ->first(['id', 'name', 'code']);

        return response()->json(['data' => $customer]);
    }

    public function index(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plans = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)
            ->with(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->withoutGlobalScope('branch')->orderBy('plan_date')])
            ->orderBy('id', 'desc')
            ->paginate(min(max((int) $request->input('per_page', 50), 1), 200));

        return response()->json($plans);
    }

    public function show($id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)
            ->where('id', $id)
            ->with(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->withoutGlobalScope('branch')->orderBy('plan_date')])
            ->first();

        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        return response()->json(['data' => $plan]);
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $validated = $request->validate([
            'week_start_date' => ['required', 'date'],
            'week_end_date' => ['required', 'date', 'after_or_equal:week_start_date'],
            'title' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'days' => ['required', 'array', 'min:1', 'max:31'],
            'days.*.plan_date' => ['required', 'date'],
            'days.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'days.*.planned_location' => ['nullable', 'string', 'max:255'],
            'days.*.planned_customer_id' => ['nullable', \App\Support\TenantRule::existsForBranch('customers')],
            'days.*.planned_area' => ['nullable', 'string', 'max:255'],
            'days.*.planned_priority' => ['nullable', Rule::in(['low', 'medium', 'high'])],
            'days.*.planned_description' => ['nullable', 'string', 'max:60000'],
            'days.*.planned_effort_minutes' => ['nullable', 'integer', 'min:0', 'max:60000'],
            'client_request_id' => ['nullable', 'string', 'max:64'],
        ]);

        // Day dates must fall inside the plan week.
        foreach ($validated['days'] as $day) {
            if ($day['plan_date'] < $validated['week_start_date'] || $day['plan_date'] > $validated['week_end_date']) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'days' => "Entry date {$day['plan_date']} is outside the plan week ({$validated['week_start_date']} → {$validated['week_end_date']}).",
                ]);
            }
        }

        // Retried save? Replay the row the first attempt already created.
        if (! empty($validated['client_request_id'])) {
            $existing = WeeklyPlan::withoutGlobalScope('branch')
                ->where('employee_id', $employee->id)
                ->where('client_request_id', $validated['client_request_id'])
                ->first();
            if ($existing) {
                return response()->json([
                    'message' => __('Weekly plan already created'),
                    'data' => $existing,
                    'idempotent_replay' => true,
                ]);
            }
        }

        $plan = \DB::transaction(function () use ($validated, $employee) {
            // Lock the employee row first — concurrent creates for the same
            // employee serialize here, so the overlap check can't be raced.
            Employee::withoutGlobalScope('branch')->where('id', $employee->id)->lockForUpdate()->firstOrFail();

            $conflict = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)
                ->where('week_start_date', '<=', $validated['week_end_date'])
                ->where('week_end_date', '>=', $validated['week_start_date'])
                ->exists();

            if ($conflict) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'week_start_date' => 'You already have a weekly plan that overlaps with the selected week.',
                ]);
            }

            $plan = WeeklyPlan::create([
                'employee_id' => $employee->id,
                'branch_id' => $employee->branch_id,
                'created_by' => Auth::id(),
                'week_start_date' => $validated['week_start_date'],
                'week_end_date' => $validated['week_end_date'],
                'title' => $validated['title'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'client_request_id' => $validated['client_request_id'] ?? null,
                'status' => 'draft',
            ]);

            $sortCounters = [];
            foreach ($validated['days'] as $day) {
                $day['planned_description'] = HtmlSanitizer::clean($day['planned_description'] ?? null);
                $date = Carbon::parse($day['plan_date']);
                $dateKey = $day['plan_date'];
                if (!isset($sortCounters[$dateKey])) {
                    $sortCounters[$dateKey] = 0;
                }
                $plan->days()->withoutGlobalScope('branch')->create([
                    'plan_date' => $day['plan_date'],
                    'branch_id' => $plan->branch_id,
                    'day_of_week' => $date->dayOfWeekIso - 1,
                    'sort_order' => $day['sort_order'] ?? $sortCounters[$dateKey],
                    'planned_location' => $day['planned_location'] ?? null,
                    'planned_customer_id' => $day['planned_customer_id'] ?? null,
                    'planned_area' => $day['planned_area'] ?? null,
                    'planned_priority' => $day['planned_priority'] ?? 'medium',
                    'planned_description' => $day['planned_description'] ?? null,
                    'planned_effort_minutes' => $day['planned_effort_minutes'] ?? null,
                ]);
                $sortCounters[$dateKey]++;
            }

            $this->logAudit('created', $plan, null, $plan->fresh()->getAttributes());

            return $plan;
        });

        $plan->load(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->withoutGlobalScope('branch')->orderBy('plan_date')]);

        return response()->json([
            'message' => __('Weekly plan created successfully'),
            'data' => $plan,
        ], 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        if ($plan->created_by !== null && $plan->created_by !== Auth::id()) {
            return response()->json([
                'message' => __('This weekly plan was assigned to you and cannot be edited.'),
            ], 403);
        }

        if (!in_array($plan->status, ['draft', 'rejected', 'plan_approved', 'executing'])) {
            return response()->json([
                'message' => __('This plan can no longer be edited in its current status.'),
            ], 403);
        }

        $oldValues = $plan->getAttributes();

        if (in_array($plan->status, ['draft', 'rejected'])) {
            $validated = $request->validate([
                'title' => ['nullable', 'string', 'max:255'],
                'notes' => ['nullable', 'string', 'max:2000'],
                'days' => ['sometimes', 'array', 'max:31'],
                'days.*.id' => ['nullable', \App\Support\TenantRule::exists('weekly_plan_days')],
                'days.*.plan_date' => ['sometimes', 'date'],
                'days.*.sort_order' => ['nullable', 'integer', 'min:0'],
                'days.*.planned_location' => ['nullable', 'string', 'max:255'],
                'days.*.planned_customer_id' => ['nullable', \App\Support\TenantRule::existsForBranch('customers')],
                'days.*.planned_area' => ['nullable', 'string', 'max:255'],
                'days.*.planned_priority' => ['nullable', Rule::in(['low', 'medium', 'high'])],
                'days.*.planned_description' => ['nullable', 'string', 'max:60000'],
                'days.*.planned_effort_minutes' => ['nullable', 'integer', 'min:0', 'max:60000'],
            ]);

            // Day dates must fall inside the plan week.
            foreach (($validated['days'] ?? []) as $day) {
                if (isset($day['plan_date']) && ($day['plan_date'] < $plan->week_start_date->toDateString() || $day['plan_date'] > $plan->week_end_date->toDateString())) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'days' => "Entry date {$day['plan_date']} is outside the plan week.",
                    ]);
                }
            }

            \DB::transaction(function () use ($validated, $plan, $oldValues) {
                $plan->update([
                    'title' => $validated['title'] ?? $plan->title,
                    'notes' => $validated['notes'] ?? $plan->notes,
                ]);

                if (isset($validated['days'])) {
                    // Delete entries not in the payload
                    $sentIds = collect($validated['days'])->pluck('id')->filter()->toArray();
                    $plan->days()->withoutGlobalScope('branch')->whereNotIn('id', $sentIds)->delete();

                    $sortCounters = [];
                    foreach ($validated['days'] as $day) {
                        $day['planned_description'] = HtmlSanitizer::clean($day['planned_description'] ?? null);
                        $dateKey = $day['plan_date'] ?? null;
                        if ($dateKey && !isset($sortCounters[$dateKey])) {
                            $sortCounters[$dateKey] = 0;
                        }
                        $sortOrder = $day['sort_order'] ?? ($dateKey ? $sortCounters[$dateKey] : 0);

                        if (!empty($day['id'])) {
                            $existing = $plan->days()->withoutGlobalScope('branch')->find($day['id']);
                            if ($existing) {
                                $existing->update([
                                    'plan_date' => $day['plan_date'] ?? $existing->plan_date,
                                    'sort_order' => $sortOrder,
                                    'planned_location' => $day['planned_location'] ?? null,
                                    'planned_customer_id' => $day['planned_customer_id'] ?? null,
                                    'planned_area' => $day['planned_area'] ?? null,
                                    'planned_priority' => $day['planned_priority'] ?? 'medium',
                                    'planned_description' => $day['planned_description'] ?? null,
                                    'planned_effort_minutes' => $day['planned_effort_minutes'] ?? null,
                                ]);
                            }
                        } else {
                            $date = isset($day['plan_date']) ? Carbon::parse($day['plan_date']) : null;
                            $plan->days()->withoutGlobalScope('branch')->create([
                                'plan_date' => $day['plan_date'],
                                'day_of_week' => $date ? ($date->dayOfWeekIso - 1) : 0,
                                'sort_order' => $sortOrder,
                                'planned_location' => $day['planned_location'] ?? null,
                                'planned_customer_id' => $day['planned_customer_id'] ?? null,
                                'planned_area' => $day['planned_area'] ?? null,
                                'planned_priority' => $day['planned_priority'] ?? 'medium',
                                'planned_description' => $day['planned_description'] ?? null,
                                'planned_effort_minutes' => $day['planned_effort_minutes'] ?? null,
                            ]);
                        }
                        if ($dateKey) {
                            $sortCounters[$dateKey]++;
                        }
                    }
                }

                $this->logAudit('updated', $plan, $oldValues, $plan->fresh()->getAttributes());
            });
        } else {
            // plan_approved: only actual_* fields editable; log every change
            $validated = $request->validate([
                'days' => ['required', 'array', 'max:31'],
                'days.*.id' => ['required', \App\Support\TenantRule::exists('weekly_plan_days')],
                'days.*.actual_location' => ['nullable', 'string', 'max:255'],
                'days.*.actual_customer_id' => ['nullable', \App\Support\TenantRule::existsForBranch('customers')],
                'days.*.actual_area' => ['nullable', 'string', 'max:255'],
                'days.*.actual_priority' => ['nullable', Rule::in(['low', 'medium', 'high'])],
                'days.*.actual_description' => ['nullable', 'string', 'max:60000'],
                'days.*.execution_notes' => ['nullable', 'string', 'max:60000'],
                'days.*.execution_latitude' => ['nullable', 'numeric', 'between:-90,90'],
                'days.*.execution_longitude' => ['nullable', 'numeric', 'between:-180,180'],
            ]);

            \DB::transaction(function () use ($validated, $plan, $oldValues) {
                $actualFields = [
                    'actual_location' => 'location',
                    'actual_area' => 'area',
                    'actual_priority' => 'priority',
                    'actual_description' => 'description',
                ];

                foreach ($validated['days'] as $day) {
                    $day['actual_description'] = HtmlSanitizer::clean($day['actual_description'] ?? null);
                    $day['execution_notes'] = HtmlSanitizer::clean($day['execution_notes'] ?? null);
                    $existing = $plan->days()->withoutGlobalScope('branch')->find($day['id']);
                    if (!$existing) {
                        continue;
                    }

                    foreach ($actualFields as $column => $field) {
                        if (array_key_exists($column, $day)) {
                            $oldValue = $existing->$column;
                            // Compare against planned value if actual is still null (first edit baseline)
                            if ($oldValue === null) {
                                $plannedColumn = 'planned_' . $field;
                                $oldValue = $existing->$plannedColumn;
                            }
                            $newValue = $day[$column];

                            if ((string)($oldValue ?? '') !== (string)($newValue ?? '')) {
                                WeeklyPlanChangeLog::create([
                                    'weekly_plan_id' => $plan->id,
                                    'weekly_plan_day_id' => $existing->id,
                                    'branch_id' => $plan->branch_id,
                                    'field' => $field,
                                    'old_value' => $oldValue,
                                    'new_value' => $newValue,
                                    'changed_by' => Auth::id(),
                                    'changed_at' => now(),
                                ]);
                            }
                        }
                    }

                    $existing->update([
                        'actual_location' => $day['actual_location'] ?? $existing->actual_location,
                        'actual_customer_id' => $day['actual_customer_id'] ?? $existing->actual_customer_id,
                        'actual_area' => $day['actual_area'] ?? $existing->actual_area,
                        'actual_priority' => $day['actual_priority'] ?? $existing->actual_priority,
                        'actual_description' => $day['actual_description'] ?? $existing->actual_description,
                        'execution_notes' => $day['execution_notes'] ?? $existing->execution_notes,
                        'execution_latitude' => $day['execution_latitude'] ?? $existing->execution_latitude,
                        'execution_longitude' => $day['execution_longitude'] ?? $existing->execution_longitude,
                    ]);
                }

                $this->logAudit('updated', $plan, $oldValues, $plan->fresh()->getAttributes(), null, 'Updated execution details on weekly plan');
            });
        }

        $plan->load(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->withoutGlobalScope('branch')->orderBy('plan_date')]);

        return response()->json([
            'message' => __('Weekly plan updated successfully'),
            'data' => $plan->fresh(),
        ]);
    }

    public function saveDayExecution(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        if (!in_array($plan->status, ['plan_approved', 'executing'])) {
            return response()->json([
                'message' => __('Only approved or in-progress plans can have execution details saved.'),
            ], 403);
        }

        $validated = $request->validate([
            'days' => ['required', 'array', 'max:31'],
            'days.*.id' => ['required', \App\Support\TenantRule::exists('weekly_plan_days')],
            'days.*.actual_location' => ['nullable', 'string', 'max:255'],
            'days.*.actual_customer_id' => ['nullable', \App\Support\TenantRule::existsForBranch('customers')],
            'days.*.actual_area' => ['nullable', 'string', 'max:255'],
            'days.*.actual_priority' => ['nullable', Rule::in(['low', 'medium', 'high'])],
            'days.*.actual_description' => ['nullable', 'string', 'max:60000'],
            'days.*.execution_notes' => ['nullable', 'string', 'max:60000'],
            'days.*.progress_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'days.*.blocker' => ['nullable', 'string', 'max:2000'],
            'days.*.execution_latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'days.*.execution_longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $actualFields = [
            'actual_location' => 'location',
            'actual_area' => 'area',
            'actual_priority' => 'priority',
            'actual_description' => 'description',
            // User-stated progress markers — no planned_* baseline exists,
            // the log shows old→new on the actual column only.
            'progress_percent' => 'progress',
            'blocker' => 'blocker',
        ];

        $oldValues = $plan->getAttributes();

        \DB::transaction(function () use ($validated, $plan, $actualFields, $oldValues) {
            foreach ($validated['days'] as $day) {
                $day['actual_description'] = HtmlSanitizer::clean($day['actual_description'] ?? null);
                $day['execution_notes'] = HtmlSanitizer::clean($day['execution_notes'] ?? null);
                $day['blocker'] = HtmlSanitizer::clean($day['blocker'] ?? null);
                $existing = $plan->days()->withoutGlobalScope('branch')->find($day['id']);
                if (!$existing) {
                    continue;
                }

                foreach ($actualFields as $column => $field) {
                    if (array_key_exists($column, $day)) {
                        $oldValue = $existing->$column;
                        if ($oldValue === null) {
                            $plannedColumn = 'planned_' . $field;
                            $oldValue = $existing->$plannedColumn;
                        }
                        $newValue = $day[$column];

                        if ((string)($oldValue ?? '') !== (string)($newValue ?? '')) {
                            WeeklyPlanChangeLog::create([
                                'weekly_plan_id' => $plan->id,
                                'weekly_plan_day_id' => $existing->id,
                                'branch_id' => $plan->branch_id,
                                'field' => $field,
                                'old_value' => $oldValue,
                                'new_value' => $newValue,
                                'changed_by' => Auth::id(),
                                'changed_at' => now(),
                            ]);
                        }
                    }
                }

                $existing->update([
                    'actual_location' => $day['actual_location'] ?? $existing->actual_location,
                    'actual_customer_id' => $day['actual_customer_id'] ?? $existing->actual_customer_id,
                    'actual_area' => $day['actual_area'] ?? $existing->actual_area,
                    'actual_priority' => $day['actual_priority'] ?? $existing->actual_priority,
                    'actual_description' => $day['actual_description'] ?? $existing->actual_description,
                    'execution_notes' => $day['execution_notes'] ?? $existing->execution_notes,
                    'progress_percent' => $day['progress_percent'] ?? $existing->progress_percent,
                    'blocker' => array_key_exists('blocker', $day) ? $day['blocker'] : $existing->blocker,
                    'execution_latitude' => $day['execution_latitude'] ?? $existing->execution_latitude,
                    'execution_longitude' => $day['execution_longitude'] ?? $existing->execution_longitude,
                ]);
            }

            // Transition to 'executing' if any day now has actual data —
            // inside the transaction so the flip can't be left half-committed.
            $plan->refresh();
            $hasActuals = $plan->days->contains(function ($day) {
                return !empty($day->actual_location)
                    || !empty($day->actual_area)
                    || !empty(strip_tags((string) $day->actual_description))
                    || !empty($day->execution_notes);
            });
            if ($hasActuals && $plan->status === 'plan_approved') {
                $plan->update(['status' => 'executing']);
            }

            $this->logAudit('updated', $plan, $oldValues, $plan->fresh()->getAttributes(), null, 'Saved execution details on weekly plan');
        });

        $plan->load(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->withoutGlobalScope('branch')->orderBy('plan_date')]);

        return response()->json([
            'message' => __('Execution details saved for selected day(s).'),
            'data' => $plan->fresh(),
        ]);
    }

    public function saveDayPlan(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        if ($plan->created_by !== null && $plan->created_by !== Auth::id()) {
            return response()->json([
                'message' => __('This weekly plan was assigned to you and cannot be edited.'),
            ], 403);
        }

        if (!in_array($plan->status, ['draft', 'rejected'])) {
            return response()->json([
                'message' => __('Only draft or rejected plans can have day details saved.'),
            ], 403);
        }

        $validated = $request->validate([
            'days' => ['required', 'array', 'max:31'],
            'days.*.id' => ['nullable', \App\Support\TenantRule::exists('weekly_plan_days')],
            'days.*.plan_date' => ['required', 'date'],
            'days.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'days.*.planned_location' => ['nullable', 'string', 'max:255'],
            'days.*.planned_customer_id' => ['nullable', \App\Support\TenantRule::existsForBranch('customers')],
            'days.*.planned_area' => ['nullable', 'string', 'max:255'],
            'days.*.planned_priority' => ['nullable', Rule::in(['low', 'medium', 'high'])],
            'days.*.planned_description' => ['nullable', 'string', 'max:60000'],
            'days.*.planned_effort_minutes' => ['nullable', 'integer', 'min:0', 'max:60000'],
        ]);

        $oldValues = $plan->getAttributes();

        \DB::transaction(function () use ($validated, $plan, $oldValues) {
            $sortCounters = [];
            foreach ($validated['days'] as $day) {
                $day['planned_description'] = HtmlSanitizer::clean($day['planned_description'] ?? null);
                $dateKey = $day['plan_date'];
                if (!isset($sortCounters[$dateKey])) {
                    $sortCounters[$dateKey] = 0;
                }
                $sortOrder = $day['sort_order'] ?? $sortCounters[$dateKey];

                if (!empty($day['id'])) {
                    $existing = $plan->days()->withoutGlobalScope('branch')->find($day['id']);
                    if ($existing) {
                        $existing->update([
                            'plan_date' => $day['plan_date'] ?? $existing->plan_date,
                            'sort_order' => $sortOrder,
                            'planned_location' => $day['planned_location'] ?? null,
                            'planned_customer_id' => $day['planned_customer_id'] ?? null,
                            'planned_area' => $day['planned_area'] ?? null,
                            'planned_priority' => $day['planned_priority'] ?? 'medium',
                            'planned_description' => $day['planned_description'] ?? null,
                            'planned_effort_minutes' => $day['planned_effort_minutes'] ?? null,
                        ]);
                    }
                } else {
                    $date = isset($day['plan_date']) ? Carbon::parse($day['plan_date']) : null;
                    $plan->days()->withoutGlobalScope('branch')->create([
                        'plan_date' => $day['plan_date'],
                        'day_of_week' => $date ? ($date->dayOfWeekIso - 1) : 0,
                        'sort_order' => $sortOrder,
                        'planned_location' => $day['planned_location'] ?? null,
                        'planned_customer_id' => $day['planned_customer_id'] ?? null,
                        'planned_area' => $day['planned_area'] ?? null,
                        'planned_priority' => $day['planned_priority'] ?? 'medium',
                        'planned_description' => $day['planned_description'] ?? null,
                    ]);
                }
                $sortCounters[$dateKey]++;
            }

            $this->logAudit('updated', $plan, $oldValues, $plan->fresh()->getAttributes(), null, 'Saved planned day details on weekly plan');
        });

        $plan->load(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->withoutGlobalScope('branch')->orderBy('plan_date')]);

        return response()->json([
            'message' => __('Day details saved successfully.'),
            'data' => $plan->fresh(),
        ]);
    }

    public function submitForReview(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        if (!in_array($plan->status, ['draft', 'rejected'])) {
            return response()->json([
                'message' => __('Only draft or rejected plans can be submitted for review.'),
            ], 403);
        }

        $validated = $request->validate([
            'late_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        // Late flag is computed by the server against the company policy
        // deadline — the caller can explain, never self-declare.
        $policy = \App\Services\HRMbot\WeeklyPlanPolicy::for(
            \App\Models\Company::find((int) session('current_company_id'))
        );
        $deadline = \App\Services\HRMbot\WeeklyPlanPolicy::deadlineFor($plan->week_start_date, $policy);
        $isLate = $deadline !== null && now()->gt($deadline);

        $oldValues = $plan->getAttributes();

        \DB::transaction(function () use ($plan, $oldValues, $validated, $isLate) {
            $plan->update([
                'status' => 'plan_pending',
                'plan_submitted_at' => now(),
                'plan_rejection_reason' => null,
                'is_late' => $isLate,
                'late_reason' => $isLate
                    ? \App\Services\HtmlSanitizer::clean($validated['late_reason'] ?? null)
                    : null,
            ]);

            $this->logAudit('submitted', $plan, $oldValues, $plan->fresh()->getAttributes(), null, 'Submitted weekly plan for review');
        });

        $this->notifyReviewers($plan->fresh('employee'), 'submitted');

        $plan->load(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days']);

        return response()->json([
            'message' => __('Weekly plan submitted for review'),
            'data' => $plan->fresh(),
        ]);
    }

    public function withdrawSubmission($id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        if ($plan->status !== 'plan_pending') {
            return response()->json([
                'message' => __('Only plans pending review can be withdrawn.'),
            ], 403);
        }

        $oldValues = $plan->getAttributes();

        \DB::transaction(function () use ($plan, $oldValues) {
            $plan->update([
                'status' => 'draft',
                'plan_submitted_at' => null,
            ]);

            $this->logAudit('updated', $plan, $oldValues, $plan->fresh()->getAttributes(), null, 'Withdrew weekly plan submission');
        });

        $plan->load(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days']);

        return response()->json([
            'message' => __('Plan submission withdrawn. You can edit and resubmit.'),
            'data' => $plan->fresh(),
        ]);
    }

    public function withdrawExecution($id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        if ($plan->status !== 'execution_pending') {
            return response()->json([
                'message' => __('Only submitted executions can be withdrawn.'),
            ], 403);
        }

        // Go back to 'executing' if there are partial actuals, otherwise 'plan_approved'
        $hasActuals = $plan->days->contains(function ($day) {
            return !empty($day->actual_location)
                || !empty($day->actual_area)
                || !empty(strip_tags((string) $day->actual_description))
                || !empty($day->execution_notes);
        });

        $oldValues = $plan->getAttributes();

        \DB::transaction(function () use ($plan, $hasActuals, $oldValues) {
            $plan->update([
                'status' => $hasActuals ? 'executing' : 'plan_approved',
                'execution_submitted_at' => null,
            ]);

            $this->logAudit('updated', $plan, $oldValues, $plan->fresh()->getAttributes(), null, 'Withdrew execution submission on weekly plan');
        });

        $plan->load(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days']);

        return response()->json([
            'message' => __('Execution submission withdrawn. You can edit and resubmit.'),
            'data' => $plan->fresh(),
        ]);
    }

    public function submitExecution($id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        if (!in_array($plan->status, ['plan_approved', 'executing'])) {
            return response()->json([
                'message' => __('Only approved or in-progress plans can be submitted for execution review.'),
            ], 403);
        }

        // Require all actual fields filled
        // actual_description and execution_notes may contain HTML; strip tags to check for content
        $missing = $plan->days->filter(function (WeeklyPlanDay $day) {
            $descText = trim(strip_tags((string) $day->actual_description));
            return empty($day->actual_location)
                || empty($day->actual_area)
                || empty($day->actual_priority)
                || empty($descText);
        });

        if ($missing->isNotEmpty()) {
            return response()->json([
                'message' => __('Please complete the actual visit details for all days before submitting.'),
                'missing_dates' => $missing->map(fn ($d) => $d->plan_date?->toDateString())->values(),
            ], 422);
        }

        $oldValues = $plan->getAttributes();

        \DB::transaction(function () use ($plan, $oldValues) {
            $plan->update([
                'status' => 'execution_pending',
                'execution_submitted_at' => now(),
                'execution_rejection_reason' => null,
            ]);

            $this->logAudit('submitted', $plan, $oldValues, $plan->fresh()->getAttributes(), null, 'Submitted weekly plan execution for final review');
        });

        $this->notifyReviewers($plan->fresh('employee'), 'execution_submitted');

        $plan->load(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days']);

        return response()->json([
            'message' => __('Execution submitted for final review'),
            'data' => $plan->fresh(),
        ]);
    }

    /**
     * End-of-week review fields — stored exactly as the user wrote them
     * (sanitized for display, never rewritten). Optionally submits the
     * execution in the same call.
     */
    public function saveReview(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        if (!in_array($plan->status, ['plan_approved', 'executing', 'execution_pending'])) {
            return response()->json([
                'message' => __('A weekly review can only be saved once the plan is approved or executing.'),
            ], 403);
        }

        $validated = $request->validate([
            'summary' => ['required', 'string', 'max:60000'],
            'achievements' => ['nullable', 'string', 'max:60000'],
            'challenges' => ['nullable', 'string', 'max:60000'],
            'next_week_focus' => ['nullable', 'string', 'max:60000'],
            'support_needed' => ['nullable', 'string', 'max:60000'],
            'submit' => ['nullable', 'boolean'],
        ]);

        $oldValues = $plan->getAttributes();

        \DB::transaction(function () use ($validated, $plan, $oldValues) {
            $plan->update([
                'review_summary' => \App\Services\HtmlSanitizer::clean($validated['summary']),
                'review_achievements' => \App\Services\HtmlSanitizer::clean($validated['achievements'] ?? null),
                'review_challenges' => \App\Services\HtmlSanitizer::clean($validated['challenges'] ?? null),
                'review_next_focus' => \App\Services\HtmlSanitizer::clean($validated['next_week_focus'] ?? null),
                'review_support_needed' => \App\Services\HtmlSanitizer::clean($validated['support_needed'] ?? null),
            ]);

            $this->logAudit('updated', $plan, $oldValues, $plan->fresh()->getAttributes(), null, 'Saved end-of-week review');
        });

        if (!empty($validated['submit'])) {
            return $this->submitExecution($id);
        }

        return response()->json([
            'message' => __('Weekly review saved'),
            'data' => $plan->fresh(),
        ]);
    }

    /**
     * Carry unfinished day entries into another week's plan, or mark
     * them deferred/cancelled on this plan. Only entries with no actual
     * work recorded can move; the server maintains carry counts and the
     * source disposition.
     */
    public function carryOver(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        $policy = \App\Services\HRMbot\WeeklyPlanPolicy::for(
            \App\Models\Company::find((int) session('current_company_id'))
        );
        if (($policy['carry_over'] ?? 'allowed') === 'disallowed') {
            return response()->json([
                'message' => __('Carrying tasks over to another week is disabled by company policy.'),
            ], 403);
        }

        $validated = $request->validate([
            'task_ids' => ['required', 'array', 'min:1', 'max:31'],
            'task_ids.*' => ['integer'],
            'action' => ['required', Rule::in(['carry', 'defer', 'cancel'])],
            'to_week_start' => ['required_if:action,carry', 'nullable', 'date'],
        ]);

        $days = $plan->days()->withoutGlobalScope('branch')
            ->whereIn('id', $validated['task_ids'])->get();

        if ($days->count() !== count(array_unique($validated['task_ids']))) {
            return response()->json(['message' => __('One or more tasks do not belong to this plan.')], 422);
        }

        $finished = $days->filter(function (WeeklyPlanDay $day) {
            return $day->disposition !== null
                || trim(strip_tags((string) $day->actual_description)) !== '';
        });
        if ($finished->isNotEmpty()) {
            return response()->json([
                'message' => __('Only tasks with no recorded outcome and no previous carry decision can be carried, deferred or cancelled.'),
            ], 422);
        }

        $result = \DB::transaction(function () use ($validated, $days, $plan, $employee) {
            if ($validated['action'] === 'carry') {
                // Resolve the target week: the Monday–Sunday week
                // containing to_week_start, matching resolve_week.
                $start = Carbon::parse($validated['to_week_start'])->startOfWeek(Carbon::MONDAY);
                $end = $start->copy()->endOfWeek(Carbon::SUNDAY);

                $target = WeeklyPlan::where('employee_id', $employee->id)
                    ->where('week_start_date', '<=', $end->toDateString())
                    ->where('week_end_date', '>=', $start->toDateString())
                    ->first();

                if ($target && !in_array($target->status, ['draft', 'rejected'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'to_week_start' => 'The target week already has a plan that is no longer editable.',
                    ]);
                }

                if (!$target) {
                    $target = WeeklyPlan::create([
                        'employee_id' => $employee->id,
                        'branch_id' => $plan->branch_id,
                        'week_start_date' => $start->toDateString(),
                        'week_end_date' => $end->toDateString(),
                        'title' => 'Week of ' . $start->format('j M Y'),
                        'status' => 'draft',
                    ]);
                }

                foreach ($days as $day) {
                    // Keep the same weekday in the target week.
                    $targetDate = $start->copy()->addDays(Carbon::parse($day->plan_date)->dayOfWeekIso - 1);
                    $target->days()->create([
                        'plan_date' => $targetDate->toDateString(),
                        'branch_id' => $target->branch_id,
                        'day_of_week' => $targetDate->dayOfWeekIso - 1,
                        'sort_order' => (int) $target->days()->where('plan_date', $targetDate->toDateString())->max('sort_order') + 1,
                        'planned_location' => $day->planned_location,
                        'planned_customer_id' => $day->planned_customer_id,
                        'planned_area' => $day->planned_area,
                        'planned_priority' => $day->planned_priority,
                        'planned_description' => $day->planned_description,
                        'planned_effort_minutes' => $day->planned_effort_minutes,
                        'carry_count' => (int) $day->carry_count + 1,
                        'carried_from_day_id' => $day->id,
                    ]);
                    $day->update(['disposition' => 'carried']);
                }

                $this->logAudit('updated', $plan, null, null, null, "Carried {$days->count()} task(s) to the week of {$start->toDateString()}");

                return ['message' => __('Tasks carried over'), 'target_plan' => $target->id, 'week' => $start->toDateString()];
            }

            $disposition = $validated['action'] === 'defer' ? 'deferred' : 'cancelled';
            $days->each->update(['disposition' => $disposition]);
            $this->logAudit('updated', $plan, null, null, null, "Marked {$days->count()} task(s) as {$disposition}");

            return ['message' => __('Tasks marked :p1', ['p1' => $disposition]), 'disposition' => $disposition];
        });

        return response()->json($result + ['data' => $plan->fresh('days')]);
    }

    public function destroy($id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        if ($plan->created_by !== null && $plan->created_by !== Auth::id()) {
            return response()->json([
                'message' => __('This weekly plan was assigned to you and cannot be deleted.'),
            ], 403);
        }

        if (!in_array($plan->status, ['draft', 'plan_pending', 'rejected', 'plan_approved', 'executing'])) {
            return response()->json([
                'message' => __('Only plans that are not submitted for execution review or completed can be deleted.'),
            ], 403);
        }

        $oldValues = $plan->getAttributes();
        $planName = $plan->title ?? "weekly plan #{$plan->id}";

        \DB::transaction(function () use ($plan, $oldValues, $planName) {
            $plan->delete();

            $this->logAudit('deleted', null, $oldValues, null, $planName);
        });

        return response()->json(['message' => __('Weekly plan deleted successfully')]);
    }

    /**
     * Submit a single day's plan for approval (day-level approval flow).
     * The plan stays in draft status, but the day transitions to 'pending'.
     */
    public function submitDayForApproval(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        if ($plan->created_by !== null && $plan->created_by !== Auth::id()) {
            return response()->json([
                'message' => __('This weekly plan was assigned to you and cannot be edited.'),
            ], 403);
        }

        $validated = $request->validate([
            'plan_date' => ['required', 'date'],
        ]);

        // A plan_date can hold multiple entries — they move together, so
        // no row can be left draft while its siblings go pending.
        $days = $plan->days()->withoutGlobalScope('branch')->where('plan_date', $validated['plan_date'])->get();
        if ($days->isEmpty()) {
            return response()->json(['message' => __('Day not found in this plan.')], 404);
        }

        if ($days->contains(fn ($d) => !in_array($d->day_status, ['draft', 'rejected']))) {
            return response()->json([
                'message' => __('Only draft or rejected days can be submitted for approval.'),
            ], 403);
        }

        // Require at least one entry with a planned_location
        $hasContent = $plan->days()->withoutGlobalScope('branch')
            ->where('plan_date', $validated['plan_date'])
            ->whereNotNull('planned_location')
            ->where('planned_location', '!=', '')
            ->exists();

        if (!$hasContent) {
            return response()->json([
                'message' => __('Please fill in at least the customer name for this day before submitting.'),
            ], 422);
        }

        $planDate = $days->first()->plan_date?->toDateString() ?? $validated['plan_date'];
        $oldDayStatus = $days->first()->day_status;

        \DB::transaction(function () use ($days, $plan, $planDate, $oldDayStatus) {
            $days->each->update([
                'day_status' => 'pending',
                'day_submitted_at' => now(),
                'day_rejection_reason' => null,
            ]);

            $this->logAudit('submitted', $plan, ['day_date' => $planDate, 'day_status' => $oldDayStatus], ['day_date' => $planDate, 'day_status' => 'pending'], null, "Submitted day {$planDate} for approval on weekly plan");
        });

        $plan->load(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->withoutGlobalScope('branch')->orderBy('plan_date')]);

        return response()->json([
            'message' => __('Day submitted for approval'),
            'data' => $plan->fresh(),
        ]);
    }

    /**
     * Withdraw a single day's submission (back to draft).
     */
    public function withdrawDaySubmission(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $plan = WeeklyPlan::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$plan) {
            return response()->json(['message' => __('Weekly plan not found.')], 404);
        }

        $validated = $request->validate([
            'plan_date' => ['required', 'date'],
        ]);

        $days = $plan->days()->withoutGlobalScope('branch')->where('plan_date', $validated['plan_date'])->get();
        if ($days->isEmpty()) {
            return response()->json(['message' => __('Day not found in this plan.')], 404);
        }

        if ($days->contains(fn ($d) => $d->day_status !== 'pending')) {
            return response()->json([
                'message' => __('Only pending days can be withdrawn.'),
            ], 403);
        }

        $planDate = $days->first()->plan_date?->toDateString() ?? $validated['plan_date'];

        \DB::transaction(function () use ($days, $plan, $planDate) {
            $days->each->update([
                'day_status' => 'draft',
                'day_submitted_at' => null,
            ]);

            $this->logAudit('updated', $plan, ['day_date' => $planDate, 'day_status' => 'pending'], ['day_date' => $planDate, 'day_status' => 'draft'], null, "Withdrew day {$planDate} submission on weekly plan");
        });

        $plan->load(['planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->withoutGlobalScope('branch')->orderBy('plan_date')]);

        return response()->json([
            'message' => __('Day submission withdrawn. You can edit and resubmit.'),
            'data' => $plan->fresh(),
        ]);
    }

    /** Every company user whose role carries weekly_plan.approve, minus the actor. */
    private function notifyReviewers(WeeklyPlan $plan, string $kind, ?string $detail = null): void
    {
        // Admins hold every tenant code via the bypass (no pivot row), so
        // the code is included alongside real pivot grants.
        $roleCodes = \App\Models\Role::where('status', 'active')
            ->where(fn ($q) => $q->where('code', 'admin')
                ->orWhereHas('permissions', fn ($p) => $p->where('code', 'weekly_plan.approve')->where('permissions.status', 'active')))
            ->pluck('code');
        if ($roleCodes->isEmpty()) {
            return;
        }
        \App\Models\User::whereIn('role', $roleCodes)
            ->whereHas('companies', fn ($q) => $q->where('companies.id', $plan->company_id))
            ->where('id', '!=', Auth::id())
            ->each(fn ($u) => $u->notify(new \App\Notifications\WeeklyPlanStatusNotification(
                $plan->id,
                $plan->week_start_date?->format('j M') . ' → ' . $plan->week_end_date?->format('j M Y'),
                $plan->employee?->name ?? 'Employee',
                $kind,
                $detail,
                $plan->company_id,
            )));
    }

    private function logAudit(string $action, ?WeeklyPlan $plan, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $customDescription = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $plan?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'weekly_plan',
            'action' => $action,
            'subject_type' => 'WeeklyPlan',
            'subject_id' => $plan?->id,
            'subject_name' => $subjectName ?? ($plan?->title ?? $plan?->employee?->name ?? null),
            'description' => $customDescription ?? $this->buildDescription($action, $plan?->title ?? $plan?->employee?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $planName): string
    {
        $name = $planName ?? 'Unknown weekly plan';

        return match ($action) {
            'created' => "Created weekly plan \"{$name}\"",
            'updated' => "Updated weekly plan \"{$name}\"",
            'deleted' => "Deleted weekly plan \"{$name}\"",
            'submitted' => "Submitted weekly plan \"{$name}\" for review",
            default => "{$action} weekly plan \"{$name}\"",
        };
    }
}
