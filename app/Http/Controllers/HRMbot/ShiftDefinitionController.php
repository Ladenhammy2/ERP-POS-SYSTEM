<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\ShiftDefinition;
use App\Support\BranchScope;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use App\Support\TableParams;

class ShiftDefinitionController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = ShiftDefinition::query();
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where('name', 'like', "%{$search}%");
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('crosses_midnight')) {
            $query->where('crosses_midnight', $request->boolean('crosses_midnight'));
        }

        $this->applySort($query, $request, [
            'name' => 'shift_definitions.name',
            'start_time' => 'shift_definitions.start_time',
            'end_time' => 'shift_definitions.end_time',
            'crosses_midnight' => 'shift_definitions.crosses_midnight',
            'grace_minutes' => 'shift_definitions.grace_minutes',
            'break_duration_minutes' => 'shift_definitions.break_duration_minutes',
            'is_active' => 'shift_definitions.is_active',
        ], 'shift_definitions.name', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'shift-definitions', 'Shift Definitions')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'value' => fn($row) => $row->name],
            ['name' => 'start_time', 'label' => __('Start'), 'value' => fn($row) => $row->start_time],
            ['name' => 'end_time', 'label' => 'End', 'value' => fn($row) => $row->end_time],
            ['name' => 'crosses_midnight', 'label' => __('Overnight'), 'value' => fn($row) => $row->crosses_midnight ? 'Yes' : 'No'],
            ['name' => 'grace_minutes', 'label' => __('Grace Minutes'), 'value' => fn($row) => $row->grace_minutes],
            ['name' => 'break_duration_minutes', 'label' => __('Break Minutes'), 'value' => fn($row) => $row->break_duration_minutes],
            ['name' => 'is_active', 'label' => __('Status'), 'value' => fn($row) => $row->is_active ? 'Active' : 'Inactive'],
        ];
    }

    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->get('search', ''));
        $limit = min((int) $request->get('limit', 30), 100);

        // New assignments pick from active shifts only; table filters can
        // opt into the full list with include_inactive=1.
        $query = ShiftDefinition::select(['id', 'name', 'start_time', 'end_time', 'grace_minutes'])
            ->when(!$request->boolean('include_inactive'), fn($q) => $q->where('is_active', true));

        if ($search !== '') {
            $query->where('name', 'like', "%{$search}%");
        }

        $shifts = $query->orderBy('name')->limit($limit)->get();

        return response()->json(['data' => $shifts]);
    }

    public function store(Request $request): JsonResponse
    {
        // Shift definitions are company-level config — restricted holders
        // read but never mutate them.
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'crosses_midnight' => ['boolean'],
            'grace_minutes' => ['integer', 'min:0', 'max:120'],
            'break_duration_minutes' => ['integer', 'min:0', 'max:480'],
            'is_active' => ['boolean'],
        ]);

        $shift = ShiftDefinition::create(array_merge($validated, ['branch_id' => null]));

        $this->logAudit('created', $shift, null, $shift->getAttributes());

        return response()->json([
            'message' => __('Shift definition created successfully'),
            'data' => $shift,
        ], 201);
    }

    public function show(ShiftDefinition $shiftDefinition): JsonResponse
    {
        $this->logAudit('viewed', $shiftDefinition);

        return response()->json(['data' => $shiftDefinition]);
    }

    public function update(Request $request, ShiftDefinition $shiftDefinition): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'crosses_midnight' => ['boolean'],
            'grace_minutes' => ['integer', 'min:0', 'max:120'],
            'break_duration_minutes' => ['integer', 'min:0', 'max:480'],
            'is_active' => ['boolean'],
        ]);

        $oldValues = $shiftDefinition->getAttributes();

        $shiftDefinition->update($validated);

        $this->logAudit('updated', $shiftDefinition, $oldValues, $shiftDefinition->fresh()->getAttributes());

        return response()->json([
            'message' => __('Shift definition updated successfully'),
            'data' => $shiftDefinition->fresh(),
        ]);
    }

    public function destroy(ShiftDefinition $shiftDefinition): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $oldValues = $shiftDefinition->getAttributes();
        $shiftName = $shiftDefinition->name;

        $shiftDefinition->delete();

        $this->logAudit('deleted', null, $oldValues, null, $shiftName);

        return response()->json(['message' => __('Shift definition deleted successfully')]);
    }

    private function logAudit(string $action, ?ShiftDefinition $shift, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $shift?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'shift',
            'action' => $action,
            'subject_type' => 'ShiftDefinition',
            'subject_id' => $shift?->id,
            'subject_name' => $subjectName ?? ($shift?->name ?? null),
            'description' => $this->buildDescription($action, $shift?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $shiftName): string
    {
        $name = $shiftName ?? 'Unknown shift';

        return match ($action) {
            'created' => "Created shift \"{$name}\"",
            'updated' => "Updated shift \"{$name}\"",
            'deleted' => "Deleted shift \"{$name}\"",
            'viewed' => "Viewed shift \"{$name}\"",
            default => "{$action} shift \"{$name}\"",
        };
    }
}
