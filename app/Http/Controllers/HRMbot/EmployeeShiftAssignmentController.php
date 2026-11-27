<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeShiftAssignment;
use App\Models\HRMbot\ShiftDefinition;
use App\Support\BranchScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use App\Support\TableParams;

class EmployeeShiftAssignmentController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = EmployeeShiftAssignment::with(['employee.department', 'shiftDefinition'])
            ->select('employee_shift_assignments.*')
            ->leftJoin('employees', 'employees.id', '=', 'employee_shift_assignments.employee_id')
            ->leftJoin('shift_definitions', 'shift_definitions.id', '=', 'employee_shift_assignments.shift_definition_id');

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
                    ->orWhere('shift_definitions.name', 'like', "%{$search}%")
                    ->orWhere('employee_shift_assignments.recording_method', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('employee_shift_assignments.employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('shift_definition_id')) {
            $query->where('employee_shift_assignments.shift_definition_id', $request->integer('shift_definition_id'));
        }

        if ($request->filled('day_of_week')) {
            $query->whereJsonContains('employee_shift_assignments.days_of_week', $request->integer('day_of_week'));
        }

        if ($request->filled('recording_method')) {
            $query->where('employee_shift_assignments.recording_method', $request->input('recording_method'));
        }

        if ($request->filled('active') && $request->boolean('active')) {
            $query->where(function ($q) {
                $q->whereNull('employee_shift_assignments.effective_to')
                    ->orWhere('employee_shift_assignments.effective_to', '>=', now()->toDateString());
            });
        }

        $this->applySort($query, $request, [
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'shift' => 'shift_definitions.name',
            'effective_from' => 'employee_shift_assignments.effective_from',
            'effective_to' => 'employee_shift_assignments.effective_to',
            'days_of_week' => 'employee_shift_assignments.days_of_week',
            'recording_method' => 'employee_shift_assignments.recording_method',
        ], 'employee_shift_assignments.id', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'shift-assignments', 'Shift Assignments')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'employee', 'label' => __('Employee'), 'value' => fn($row) => $row->employee?->name],
            ['name' => 'employee_number', 'label' => __('Employee #'), 'value' => fn($row) => $row->employee?->employee_number],
            ['name' => 'shift', 'label' => __('Shift'), 'value' => fn($row) => $row->shiftDefinition?->name],
            ['name' => 'effective_from', 'label' => __('From'), 'value' => fn($row) => $row->effective_from, 'format' => 'date'],
            ['name' => 'effective_to', 'label' => 'To', 'value' => fn($row) => $row->effective_to, 'format' => 'date'],
            ['name' => 'days_of_week', 'label' => __('Days'), 'value' => fn($row) => $this->formatDays($row->days_of_week)],
            ['name' => 'recording_method', 'label' => __('Recording'), 'value' => fn($row) => $row->recording_method],
        ];
    }

    public function show(EmployeeShiftAssignment $shiftAssignment): JsonResponse
    {
        $shiftAssignment->load(['employee.department', 'shiftDefinition']);

        return response()->json(['data' => $shiftAssignment]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $this->normalizeDaysOfWeek($validated);

        $this->assertAssignableShift((int) $validated['shift_definition_id']);

        // Employee-owned row — the assignment sits at the employee's
        // branch so branch HR sees their own schedules.
        $employee = Employee::findOrFail($validated['employee_id']);
        if ($employee->status !== 'active') {
            return response()->json([
                'message' => __('Only active employees can be processed — :name is :status.', ['name' => $employee->name, 'status' => $employee->status]),
            ], 422);
        }
        $validated['branch_id'] = $employee->branch_id;

        $assignment = DB::transaction(function () use ($validated) {
            $assignment = EmployeeShiftAssignment::create($validated);
            $this->logAudit('created', $assignment, null, $assignment->getAttributes());
            return $assignment;
        });

        $assignment->load(['employee.department', 'shiftDefinition']);

        return response()->json([
            'message' => __('Shift assignment created successfully'),
            'data' => $assignment,
        ], 201);
    }

    public function update(Request $request, EmployeeShiftAssignment $shiftAssignment): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $this->normalizeDaysOfWeek($validated);

        // The definition may only *change* to an assignable (active, live)
        // one — keeping an already-bound inactive reference stays allowed.
        if ((int) $validated['shift_definition_id'] !== $shiftAssignment->shift_definition_id) {
            $this->assertAssignableShift((int) $validated['shift_definition_id']);
        }

        DB::transaction(function () use ($validated, $shiftAssignment) {
            $oldValues = $shiftAssignment->getAttributes();
            $shiftAssignment->update($validated);
            $this->logAudit('updated', $shiftAssignment, $oldValues, $shiftAssignment->fresh()->getAttributes());
        });

        $shiftAssignment->load(['employee.department', 'shiftDefinition']);

        return response()->json([
            'message' => __('Shift assignment updated successfully'),
            'data' => $shiftAssignment->fresh(),
        ]);
    }

    public function destroy(EmployeeShiftAssignment $shiftAssignment): JsonResponse
    {
        DB::transaction(function () use ($shiftAssignment) {
            $oldValues = $shiftAssignment->getAttributes();
            $shiftAssignment->delete();
            $this->logAudit('deleted', null, $oldValues, null,
                $shiftAssignment->employee?->name,
                "Ended shift assignment for \"{$shiftAssignment->employee?->name}\"");
        });

        return response()->json(['message' => __('Shift assignment deleted successfully')]);
    }

    private function rules(): array
    {
        return [
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'shift_definition_id' => ['required', \App\Support\TenantRule::existsForBranch('shift_definitions')],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'days_of_week' => ['nullable', 'array', 'max:7'],
            'days_of_week.*' => ['integer', 'min:0', 'max:6', 'distinct'],
            'recording_method' => ['nullable', 'in:POSITIVE,NEGATIVE,OVERTIME_ONLY'],
        ];
    }

    private function normalizeDaysOfWeek(array &$validated): void
    {
        // An empty selection means "applies every day", the same as an
        // omitted one — store NULL so the engine's whereNull arm matches.
        if (array_key_exists('days_of_week', $validated) && empty($validated['days_of_week'])) {
            $validated['days_of_week'] = null;
        }
    }

    private function formatDays(?array $days): string
    {
        static $names = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

        if (empty($days)) {
            return 'Every day';
        }

        return implode(', ', array_map(fn ($d) => $names[$d] ?? (string) $d, $days));
    }

    private function assertAssignableShift(int $shiftDefinitionId): void
    {
        // Scoped lookup — a trashed or cross-tenant id resolves to null even
        // though the plain exists rule already passed it.
        $definition = ShiftDefinition::find($shiftDefinitionId);

        if (!$definition || !$definition->is_active) {
            throw ValidationException::withMessages([
                'shift_definition_id' => 'The selected shift is inactive or deleted.',
            ]);
        }
    }

    private function logAudit(string $action, ?EmployeeShiftAssignment $assignment, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $description = null): void
    {
        $employeeName = $assignment?->employee?->name ?? $subjectName;

        AuditLog::create([
            'company_id' => $assignment?->company_id ?? session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'shift_assignment',
            'action' => $action,
            'subject_type' => 'EmployeeShiftAssignment',
            'subject_id' => $assignment?->id,
            'subject_name' => $employeeName,
            'description' => $description ?? match ($action) {
                'created' => "Assigned \"{$assignment?->shiftDefinition?->name}\" to \"{$employeeName}\"",
                'updated' => "Updated shift assignment for \"{$employeeName}\"",
                default => "{$action} shift assignment for \"{$employeeName}\"",
            },
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
