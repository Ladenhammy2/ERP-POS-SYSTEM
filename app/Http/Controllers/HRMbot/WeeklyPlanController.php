<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\Employee;
use App\Models\HRMbot\WeeklyPlan;
use App\Models\HRMbot\WeeklyPlanDay;
use App\Models\HRMbot\AuditLog;
use App\Services\HtmlSanitizer;
use App\Support\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Carbon\Carbon;
use App\Support\TableParams;

class WeeklyPlanController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = WeeklyPlan::with(['employee.department', 'planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer'])
            ->select('weekly_plans.*')
            ->leftJoin('employees', 'employees.id', '=', 'weekly_plans.employee_id');

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $nameExpression = DB::getDriverName() === 'sqlite'
                ? "employees.first_name || ' ' || employees.last_name"
                : "CONCAT(employees.first_name, ' ', employees.last_name)";

            $query->where(function ($q) use ($search, $nameExpression) {
                $q->where('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhereRaw("{$nameExpression} LIKE ?", ["%{$search}%"])
                    ->orWhere('weekly_plans.title', 'like', "%{$search}%")
                    ->orWhere('weekly_plans.notes', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('weekly_plans.employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('from')) {
            $query->where('weekly_plans.week_start_date', '>=', $request->from);
        }

        if ($request->filled('to')) {
            $query->where('weekly_plans.week_end_date', '<=', $request->to);
        }

        $statusCounts = (clone $query)
            ->select('weekly_plans.status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('weekly_plans.status')
            ->pluck('aggregate', 'status')
            ->toArray();

        if ($request->filled('status')) {
            $statuses = array_filter(explode(',', (string) $request->input('status')));
            count($statuses) > 1
                ? $query->whereIn('weekly_plans.status', $statuses)
                : $query->where('weekly_plans.status', $statuses[0] ?? '');
        }

        $this->applySort($query, $request, [
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'title' => 'weekly_plans.title',
            'week_start_date' => 'weekly_plans.week_start_date',
            'week_end_date' => 'weekly_plans.week_end_date',
            'status' => 'weekly_plans.status',
            'created_at' => 'weekly_plans.created_at',
        ], 'weekly_plans.id', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'weekly-plans', 'Weekly Plans')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);
        $paginator = $query->paginate($perPage);

        return response()->json($paginator->toArray() + ['status_counts' => $statusCounts]);
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'employee', 'label' => __('Employee'), 'accessor' => fn($row) => $row->employee ? trim($row->employee->first_name . ' ' . $row->employee->last_name) : null],
            ['name' => 'employee_number', 'label' => __('Employee #'), 'accessor' => fn($row) => $row->employee?->employee_number],
            ['name' => 'title', 'label' => __('Title'), 'accessor' => fn($row) => $row->title],
            ['name' => 'week_start_date', 'label' => __('Week Start'), 'accessor' => fn($row) => $row->week_start_date],
            ['name' => 'week_end_date', 'label' => __('Week End'), 'accessor' => fn($row) => $row->week_end_date],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn($row) => $row->status],
            ['name' => 'plan_approver', 'label' => __('Plan Approver'), 'accessor' => fn($row) => $row->planApprover?->name],
            ['name' => 'execution_approver', 'label' => __('Execution Approver'), 'accessor' => fn($row) => $row->executionApprover?->name],
        ];
    }

    /** Validation rules for plan creation — the assistant form schema
     *  reads these so tool output and the page always agree. */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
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
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());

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
            $existing = WeeklyPlan::where('client_request_id', $validated['client_request_id'])->first();
            if ($existing) {
                return response()->json([
                    'message' => __('Weekly plan already created'),
                    'data' => $existing->load(['employee.department', 'planApprover', 'executionApprover', 'days']),
                    'idempotent_replay' => true,
                ]);
            }
        }

        $plan = \DB::transaction(function () use ($validated) {
            // Lock the employee row first — concurrent creates for the same
            // employee serialize here, so the overlap check can't be raced.
            Employee::where('id', $validated['employee_id'])->lockForUpdate()->firstOrFail();

            $conflict = WeeklyPlan::where('employee_id', $validated['employee_id'])
                ->where(function ($q) use ($validated) {
                    $q->where('week_start_date', '<=', $validated['week_end_date'])
                        ->where('week_end_date', '>=', $validated['week_start_date']);
                })
                ->exists();

            if ($conflict) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'week_start_date' => 'This employee already has a weekly plan that overlaps with the selected week.',
                ]);
            }

            $plan = WeeklyPlan::create([
                'employee_id' => $validated['employee_id'],
                // Employee-owned row — the plan lives at the employee's
                // branch, not the planner's session pin.
                'branch_id' => Employee::withoutGlobalScopes()->whereKey($validated['employee_id'])->value('branch_id'),
                'created_by' => Auth::id(),
                'week_start_date' => $validated['week_start_date'],
                'week_end_date' => $validated['week_end_date'],
                'title' => $validated['title'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'client_request_id' => $validated['client_request_id'] ?? null,
                'status' => 'draft',
            ]);

            // Group days by plan_date to compute sort_order per date
            $sortCounters = [];
            foreach ($validated['days'] as $day) {
                $day['planned_description'] = HtmlSanitizer::clean($day['planned_description'] ?? null);
                $date = Carbon::parse($day['plan_date']);
                $dateKey = $day['plan_date'];
                if (!isset($sortCounters[$dateKey])) {
                    $sortCounters[$dateKey] = 0;
                }
                $plan->days()->create([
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

            $this->logAudit('created', $plan, null, $plan->getAttributes());

            return $plan;
        });

        $plan->load(['employee.department', 'planApprover', 'executionApprover', 'days']);

        // Staff-created plans are assigned — tell the employee (unless the
        // planner entered their own week, where a notice is just noise).
        if ((int) ($plan->employee?->user_id ?? 0) !== (int) Auth::id()) {
            $this->notifyEmployee($plan->fresh('employee.user'), 'assigned');
        }

        return response()->json([
            'message' => __('Weekly plan created as draft — submit it for review to enter the approval queue.'),
            'data' => $plan,
        ], 201);
    }

    public function show(WeeklyPlan $weeklyPlan): JsonResponse
    {
        $weeklyPlan->load(['employee.department', 'planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->orderBy('plan_date')]);

        $this->logAudit('viewed', $weeklyPlan);

        return response()->json(['data' => $weeklyPlan]);
    }

    public function update(Request $request, WeeklyPlan $weeklyPlan): JsonResponse
    {
        if (!in_array($weeklyPlan->status, ['draft', 'rejected'])) {
            return response()->json([
                'message' => __('Only draft or rejected weekly plans can be edited.'),
            ], 403);
        }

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
        ]);

        // Day dates must fall inside the plan week.
        foreach (($validated['days'] ?? []) as $day) {
            if (isset($day['plan_date']) && ($day['plan_date'] < $weeklyPlan->week_start_date->toDateString() || $day['plan_date'] > $weeklyPlan->week_end_date->toDateString())) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'days' => "Entry date {$day['plan_date']} is outside the plan week.",
                ]);
            }
        }

        $oldValues = $weeklyPlan->getAttributes();

        \DB::transaction(function () use ($validated, $weeklyPlan) {
            $weeklyPlan->update([
                'title' => $validated['title'] ?? $weeklyPlan->title,
                'notes' => $validated['notes'] ?? $weeklyPlan->notes,
            ]);

            if (isset($validated['days'])) {
                // Delete entries not in the payload
                $sentIds = collect($validated['days'])->pluck('id')->filter()->toArray();
                $weeklyPlan->days()->whereNotIn('id', $sentIds)->delete();

                // Compute sort_order per date
                $sortCounters = [];
                foreach ($validated['days'] as $day) {
                    $day['planned_description'] = HtmlSanitizer::clean($day['planned_description'] ?? null);
                    $dateKey = $day['plan_date'] ?? null;
                    if ($dateKey && !isset($sortCounters[$dateKey])) {
                        $sortCounters[$dateKey] = 0;
                    }
                    $sortOrder = $day['sort_order'] ?? ($dateKey ? $sortCounters[$dateKey] : 0);

                    if (!empty($day['id'])) {
                        $existing = $weeklyPlan->days()->find($day['id']);
                        if ($existing) {
                            $existing->update([
                                'plan_date' => $day['plan_date'] ?? $existing->plan_date,
                                'sort_order' => $sortOrder,
                                'planned_location' => $day['planned_location'] ?? null,
                                'planned_customer_id' => $day['planned_customer_id'] ?? null,
                                'planned_area' => $day['planned_area'] ?? null,
                                'planned_priority' => $day['planned_priority'] ?? 'medium',
                                'planned_description' => $day['planned_description'] ?? null,
                            ]);
                        }
                    } else {
                        // New entry
                        $date = isset($day['plan_date']) ? Carbon::parse($day['plan_date']) : null;
                        $weeklyPlan->days()->create([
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
                    if ($dateKey) {
                        $sortCounters[$dateKey]++;
                    }
                }
            }
        });

        $weeklyPlan->load(['employee.department', 'planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->orderBy('plan_date')]);

        $this->logAudit('updated', $weeklyPlan, $oldValues, $weeklyPlan->fresh()->getAttributes());

        return response()->json([
            'message' => __('Weekly plan updated successfully'),
            'data' => $weeklyPlan->fresh(),
        ]);
    }

    public function submitForReview(WeeklyPlan $weeklyPlan): JsonResponse
    {
        if (!in_array($weeklyPlan->status, ['draft', 'rejected'])) {
            return response()->json([
                'message' => __('Only draft or rejected plans can be submitted for review.'),
            ], 403);
        }

        // Late flag is computed server-side against the company policy
        // deadline — same rule as the self-service submit.
        $policy = \App\Services\HRMbot\WeeklyPlanPolicy::for(
            \App\Models\Company::find((int) session('current_company_id'))
        );
        $deadline = \App\Services\HRMbot\WeeklyPlanPolicy::deadlineFor($weeklyPlan->week_start_date, $policy);
        $isLate = $deadline !== null && now()->gt($deadline);

        $oldValues = $weeklyPlan->getAttributes();

        \DB::transaction(function () use ($weeklyPlan, $oldValues, $isLate) {
            $weeklyPlan->update([
                'status' => 'plan_pending',
                'plan_submitted_at' => now(),
                'plan_rejection_reason' => null,
                'is_late' => $isLate,
            ]);

            $this->logAudit('submitted', $weeklyPlan, $oldValues, $weeklyPlan->fresh()->getAttributes(), null, 'Submitted weekly plan for review');
        });

        // Reviewers are told a plan arrived; when staff submit FOR an
        // employee, the employee is told their week entered the queue.
        $fresh = $weeklyPlan->fresh('employee.user');
        $this->notifyReviewers($fresh, 'submitted');
        if ((int) ($fresh->employee?->user_id ?? 0) !== (int) Auth::id()) {
            $this->notifyEmployee($fresh, 'submitted');
        }

        $weeklyPlan->load(['employee.department', 'planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days']);

        return response()->json([
            'message' => __('Weekly plan submitted for review'),
            'data' => $weeklyPlan->fresh(),
        ]);
    }

    public function destroy(WeeklyPlan $weeklyPlan): JsonResponse
    {
        if ($weeklyPlan->status === 'completed') {
            return response()->json([
                'message' => __('Cannot delete a completed weekly plan.'),
            ], 403);
        }

        $oldValues = $weeklyPlan->getAttributes();
        $planName = $weeklyPlan->title ?? $weeklyPlan->employee?->name ?? null;

        \DB::transaction(function () use ($weeklyPlan, $oldValues, $planName) {
            $weeklyPlan->delete();

            $this->logAudit('deleted', null, $oldValues, null, $planName);
        });

        return response()->json(['message' => __('Weekly plan deleted successfully')]);
    }

    public function approvePlan(Request $request, WeeklyPlan $weeklyPlan): JsonResponse
    {
        if ($weeklyPlan->status !== 'plan_pending') {
            return response()->json([
                'message' => __('Only plans pending review can be approved.'),
            ], 403);
        }

        // SoD — the creator can never approve their own plan, and the
        // employee can never approve their own week either: the decision
        // routes to a different weekly_plan.approve holder.
        if ($error = $this->selfDecisionError($weeklyPlan, 'approve')) {
            return $error;
        }

        $oldValues = $weeklyPlan->getAttributes();
        // "Acknowledge" = lightweight approval for routine plans (manager
        // workload) — same transition, recorded as an acknowledgement.
        $acknowledged = $request->boolean('acknowledge');

        \DB::transaction(function () use ($weeklyPlan, $oldValues, $acknowledged) {
            $weeklyPlan->update([
                'status' => 'plan_approved',
                'plan_approved_by' => Auth::id(),
                'plan_approved_at' => now(),
                'plan_rejection_reason' => null,
            ]);

            $this->logAudit('approved', $weeklyPlan, $oldValues, $weeklyPlan->fresh()->getAttributes(), null,
                $acknowledged ? 'Acknowledged weekly plan (no full review)' : 'Approved weekly plan');
        });

        $this->notifyEmployee($weeklyPlan->fresh('employee.user'), 'approved',
            $acknowledged ? 'Acknowledged by your reviewer.' : null);

        $weeklyPlan->load(['employee.department', 'planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days']);

        return response()->json([
            'message' => __('Weekly plan approved successfully'),
            'data' => $weeklyPlan->fresh(),
        ]);
    }

    public function rejectPlan(Request $request, WeeklyPlan $weeklyPlan): JsonResponse
    {
        if ($weeklyPlan->status !== 'plan_pending') {
            return response()->json([
                'message' => __('Only plans pending review can be rejected.'),
            ], 403);
        }

        // Same SoD as approval — rejecting is a decision on the queue item.
        if ($error = $this->selfDecisionError($weeklyPlan, 'reject')) {
            return $error;
        }

        $validated = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $weeklyPlan->getAttributes();

        \DB::transaction(function () use ($weeklyPlan, $validated, $oldValues) {
            $weeklyPlan->update([
                'status' => 'rejected',
                'plan_rejection_reason' => $validated['rejection_reason'] ?? null,
                // Clear any stamps from an earlier approval cycle — the new
                // review round is fresh (they're re-stamped on next approval).
                'plan_approved_by' => null,
                'plan_approved_at' => null,
            ]);

            $this->logAudit('rejected', $weeklyPlan, $oldValues, $weeklyPlan->fresh()->getAttributes(), null, 'Rejected weekly plan');
        });

        $this->notifyEmployee($weeklyPlan->fresh('employee.user'), 'rejected', $validated['rejection_reason'] ?? null);

        $weeklyPlan->load(['employee.department', 'planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days']);

        return response()->json([
            'message' => __('Weekly plan rejected and returned to draft'),
            'data' => $weeklyPlan->fresh(),
        ]);
    }

    public function approveExecution(Request $request, WeeklyPlan $weeklyPlan): JsonResponse
    {
        if ($weeklyPlan->status !== 'execution_pending') {
            return response()->json([
                'message' => __('Only submitted executions can be approved.'),
            ], 403);
        }

        // Same SoD as the plan stage — the execution decision is a
        // judgement on the employee's work, never by creator or owner.
        if ($error = $this->selfDecisionError($weeklyPlan, 'approve')) {
            return $error;
        }

        $oldValues = $weeklyPlan->getAttributes();

        \DB::transaction(function () use ($weeklyPlan, $oldValues) {
            $weeklyPlan->update([
                'status' => 'completed',
                'execution_approved_by' => Auth::id(),
                'execution_approved_at' => now(),
                'execution_rejection_reason' => null,
            ]);

            $this->logAudit('approved', $weeklyPlan, $oldValues, $weeklyPlan->fresh()->getAttributes(), null, 'Approved execution of weekly plan');
        });

        $this->notifyEmployee($weeklyPlan->fresh('employee.user'), 'execution_approved');

        $weeklyPlan->load(['employee.department', 'planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days']);

        return response()->json([
            'message' => __('Execution approved successfully. Plan completed.'),
            'data' => $weeklyPlan->fresh(),
        ]);
    }

    public function rejectExecution(Request $request, WeeklyPlan $weeklyPlan): JsonResponse
    {
        if ($weeklyPlan->status !== 'execution_pending') {
            return response()->json([
                'message' => __('Only submitted executions can be rejected.'),
            ], 403);
        }

        if ($error = $this->selfDecisionError($weeklyPlan, 'reject')) {
            return $error;
        }

        $validated = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $weeklyPlan->getAttributes();

        \DB::transaction(function () use ($weeklyPlan, $validated, $oldValues) {
            $weeklyPlan->update([
                'execution_rejection_reason' => $validated['rejection_reason'] ?? null,
            ]);

            // Set status back to 'executing' if there are partial actuals, otherwise 'plan_approved'
            $hasActuals = $weeklyPlan->days->contains(function ($day) {
                return !empty($day->actual_location)
                    || !empty($day->actual_area)
                    || !empty(strip_tags((string) $day->actual_description))
                    || !empty($day->execution_notes);
            });
            $weeklyPlan->update(['status' => $hasActuals ? 'executing' : 'plan_approved']);

            $this->logAudit('rejected', $weeklyPlan, $oldValues, $weeklyPlan->fresh()->getAttributes(), null, 'Rejected execution of weekly plan');
        });

        $this->notifyEmployee($weeklyPlan->fresh('employee.user'), 'execution_rejected', $validated['rejection_reason'] ?? null);

        $weeklyPlan->load(['employee.department', 'planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days']);

        return response()->json([
            'message' => __('Execution rejected. Employee may re-edit and resubmit.'),
            'data' => $weeklyPlan->fresh(),
        ]);
    }

    public function changes(WeeklyPlan $weeklyPlan): JsonResponse
    {
        $weeklyPlan->load(['employee.department', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->orderBy('plan_date')]);

        $diff = $weeklyPlan->days->map(function (WeeklyPlanDay $day) {
            $fields = ['location', 'area', 'priority', 'description'];
            $changes = [];
            foreach ($fields as $field) {
                $plannedKey = 'planned_' . $field;
                $actualKey = 'actual_' . $field;
                $planned = $day->$plannedKey;
                $actual = $day->$actualKey;
                if ((string)($planned ?? '') !== (string)($actual ?? '')) {
                    $changes[] = [
                        'field' => $field,
                        'planned' => $planned,
                        'actual' => $actual,
                    ];
                }
            }
            return [
                'day_id' => $day->id,
                'plan_date' => $day->plan_date?->toDateString(),
                'changes' => $changes,
            ];
        })->values();

        $logs = $weeklyPlan->changeLogs()
            ->with(['changer', 'weeklyPlanDay'])
            ->orderBy('changed_at')
            ->get();

        return response()->json([
            'data' => [
                'plan' => $weeklyPlan,
                'diff' => $diff,
                'logs' => $logs,
            ],
        ]);
    }

    /**
     * Approve a single day's plan (day-level approval).
     */
    public function approveDay(Request $request, WeeklyPlan $weeklyPlan): JsonResponse
    {
        $validated = $request->validate([
            'plan_date' => ['required', 'date'],
        ]);

        $day = $weeklyPlan->days()->where('plan_date', $validated['plan_date'])->first();
        if (!$day) {
            return response()->json(['message' => __('Day not found in this plan.')], 404);
        }

        if ($day->day_status !== 'pending') {
            return response()->json([
                'message' => __('Only pending days can be approved.'),
            ], 403);
        }

        $oldValues = $day->getAttributes();

        \DB::transaction(function () use ($weeklyPlan, $day, $oldValues) {
            $day->update([
                'day_status' => 'approved',
                'day_approved_by' => Auth::id(),
                'day_approved_at' => now(),
                'day_rejection_reason' => null,
            ]);

            $this->logAudit('approved', $weeklyPlan, $oldValues, $day->fresh()->getAttributes(), null, "Approved day {$day->plan_date?->toDateString()} of weekly plan");
        });

        $weeklyPlan->load(['employee.department', 'planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->orderBy('plan_date')]);

        return response()->json([
            'message' => __('Day approved successfully'),
            'data' => $weeklyPlan->fresh(),
        ]);
    }

    /**
     * Reject a single day's plan (day-level rejection — back to draft).
     */
    public function rejectDay(Request $request, WeeklyPlan $weeklyPlan): JsonResponse
    {
        $validated = $request->validate([
            'plan_date' => ['required', 'date'],
            'rejection_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $day = $weeklyPlan->days()->where('plan_date', $validated['plan_date'])->first();
        if (!$day) {
            return response()->json(['message' => __('Day not found in this plan.')], 404);
        }

        if ($day->day_status !== 'pending') {
            return response()->json([
                'message' => __('Only pending days can be rejected.'),
            ], 403);
        }

        $oldValues = $day->getAttributes();

        \DB::transaction(function () use ($weeklyPlan, $day, $validated, $oldValues) {
            $day->update([
                'day_status' => 'rejected',
                'day_rejection_reason' => $validated['rejection_reason'] ?? null,
            ]);

            $this->logAudit('rejected', $weeklyPlan, $oldValues, $day->fresh()->getAttributes(), null, "Rejected day {$day->plan_date?->toDateString()} of weekly plan");
        });

        $weeklyPlan->load(['employee.department', 'planApprover', 'executionApprover', 'days.plannedCustomer', 'days.actualCustomer', 'days' => fn ($q) => $q->orderBy('plan_date')]);

        return response()->json([
            'message' => __('Day rejected and returned to employee for revision'),
            'data' => $weeklyPlan->fresh(),
        ]);
    }

    /**
     * SoD for review decisions — neither the plan's creator nor the
     * employee it belongs to may decide it; a different
     * weekly_plan.approve holder must.
     */
    private function selfDecisionError(WeeklyPlan $plan, string $verb): ?JsonResponse
    {
        if ($plan->created_by !== null && (int) $plan->created_by === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot :p1 a plan you created — another approver must review it.', ['p1' => $verb]),
            ], 403);
        }
        $plan->loadMissing('employee');
        if ((int) ($plan->employee?->user_id ?? 0) === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot :p1 your own weekly plan — it routes to another approver.', ['p1' => $verb]),
            ], 403);
        }
        return null;
    }

    private function notifyEmployee(WeeklyPlan $plan, string $kind, ?string $detail = null): void
    {
        $plan->employee?->user?->notify(new \App\Notifications\WeeklyPlanStatusNotification(
            $plan->id,
            $plan->week_start_date?->format('j M') . ' → ' . $plan->week_end_date?->format('j M Y'),
            $plan->employee?->name ?? 'Employee',
            $kind,
            $detail,
            $plan->company_id,
        ));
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
            'viewed' => "Viewed weekly plan \"{$name}\"",
            'approved' => "Approved weekly plan \"{$name}\"",
            'rejected' => "Rejected weekly plan \"{$name}\"",
            'submitted' => "Submitted weekly plan \"{$name}\" for review",
            default => "{$action} weekly plan \"{$name}\"",
        };
    }
}
