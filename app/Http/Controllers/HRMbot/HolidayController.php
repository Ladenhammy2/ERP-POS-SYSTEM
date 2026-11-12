<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\Holiday;
use App\Support\BranchScope;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use App\Support\TableParams;

class HolidayController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = Holiday::query();
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where('name', 'like', "%{$search}%");
        }

        if ($request->filled('year')) {
            $query->whereYear('holiday_date', $request->integer('year'));
        }

        if ($request->filled('is_recurring')) {
            $query->where('is_recurring', $request->boolean('is_recurring'));
        }

        $this->applySort($query, $request, [
            'name' => 'holidays.name',
            'holiday_date' => 'holidays.holiday_date',
            'is_recurring' => 'holidays.is_recurring',
        ], 'holidays.holiday_date', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'holidays', 'Holidays')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => 'Name', 'value' => fn($row) => $row->name],
            ['name' => 'holiday_date', 'label' => 'Date', 'value' => fn($row) => $row->holiday_date, 'format' => 'date'],
            ['name' => 'is_recurring', 'label' => 'Recurring', 'value' => fn($row) => $row->is_recurring ? 'Yes' : 'No'],
        ];
    }

    public function show(Holiday $holiday): JsonResponse
    {
        return response()->json(['data' => $holiday]);
    }

    public function store(Request $request): JsonResponse
    {
        // Holidays apply to every employee's working-day math company-wide
        // — a restricted actor must not declare one for the whole company.
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'holiday_date' => ['required', 'date'],
            'is_recurring' => ['boolean'],
        ]);

        $holiday = Holiday::create(array_merge($validated, ['branch_id' => null]));

        $this->logAudit('created', $holiday, null, $holiday->getAttributes());

        return response()->json([
            'message' => 'Holiday created successfully',
            'data' => $holiday,
        ], 201);
    }

    public function update(Request $request, Holiday $holiday): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'holiday_date' => ['required', 'date'],
            'is_recurring' => ['boolean'],
        ]);

        $oldValues = $holiday->getAttributes();

        $holiday->update($validated);

        $this->logAudit('updated', $holiday, $oldValues, $holiday->fresh()->getAttributes());

        return response()->json([
            'message' => 'Holiday updated successfully',
            'data' => $holiday->fresh(),
        ]);
    }

    public function destroy(Holiday $holiday): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $oldValues = $holiday->getAttributes();
        $holidayName = $holiday->name;

        $holiday->delete();

        $this->logAudit('deleted', null, $oldValues, null, $holidayName);

        return response()->json(['message' => 'Holiday deleted successfully']);
    }

    private function logAudit(string $action, ?Holiday $holiday, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $holiday?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'holiday',
            'action' => $action,
            'subject_type' => 'Holiday',
            'subject_id' => $holiday?->id,
            'subject_name' => $subjectName ?? ($holiday?->name ?? null),
            'description' => $this->buildDescription($action, $holiday?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $holidayName): string
    {
        $name = $holidayName ?? 'Unknown holiday';

        return match ($action) {
            'created' => "Created holiday \"{$name}\"",
            'updated' => "Updated holiday \"{$name}\"",
            'deleted' => "Deleted holiday \"{$name}\"",
            default => "{$action} holiday \"{$name}\"",
        };
    }
}
