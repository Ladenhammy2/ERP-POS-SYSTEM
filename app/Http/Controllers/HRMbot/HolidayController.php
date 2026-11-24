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
            ['name' => 'name', 'label' => __('Name'), 'value' => fn($row) => $row->name],
            ['name' => 'holiday_date', 'label' => __('Date'), 'value' => fn($row) => $row->holiday_date, 'format' => 'date'],
            ['name' => 'is_recurring', 'label' => __('Recurring'), 'value' => fn($row) => $row->is_recurring ? 'Yes' : 'No'],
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
            'status' => ['nullable', \Illuminate\Validation\Rule::in(['planned', 'confirmed'])],
        ]);

        $holiday = Holiday::create(array_merge($validated, [
            'branch_id' => null,
            'status' => $validated['status'] ?? 'confirmed',
        ]));

        $this->logAudit('created', $holiday, null, $holiday->getAttributes());
        $impacted = $this->notifyImpactedOwners([$holiday->holiday_date->toDateString()], 'declared', $holiday->name);

        return response()->json([
            'message' => __('Holiday created successfully'),
            'data' => $holiday,
        ] + $impacted, 201);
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

        $dates = [$holiday->holiday_date->toDateString()];
        if (($oldValues['holiday_date'] ?? null) && $oldValues['holiday_date'] !== $dates[0]) {
            $dates[] = \Illuminate\Support\Carbon::parse($oldValues['holiday_date'])->toDateString();
        }
        $impacted = $this->notifyImpactedOwners($dates, 'moved', $holiday->name);

        return response()->json([
            'message' => __('Holiday updated successfully'),
            'data' => $holiday->fresh(),
        ] + $impacted);
    }

    /**
     * Withdraw a holiday — the row stays on record (status=withdrawn) and
     * stops counting as a holiday everywhere; owners are notified as with
     * a delete. A withdrawn holiday can never delete.
     */
    public function withdraw(Request $request, Holiday $holiday): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        if ($holiday->status === 'withdrawn') {
            return response()->json(['message' => __('That holiday is already withdrawn.')], 422);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $oldValues = $holiday->getAttributes();
        $holiday->update([
            'status' => 'withdrawn',
            'withdrawn_reason' => \App\Services\HtmlSanitizer::clean($validated['reason']),
        ]);

        $this->logAudit('withdrawn', $holiday, $oldValues, $holiday->fresh()->getAttributes());
        $impacted = $this->notifyImpactedOwners([$holiday->holiday_date->toDateString()], 'withdrawn', $holiday->name);

        return response()->json(['message' => __('Holiday withdrawn'), 'data' => $holiday->fresh()] + $impacted);
    }

    public function destroy(Holiday $holiday): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $oldValues = $holiday->getAttributes();
        $holidayName = $holiday->name;
        $impacted = $this->notifyImpactedOwners([$holiday->holiday_date->toDateString()], 'withdrawn', $holidayName);

        $holiday->delete();

        $this->logAudit('deleted', null, $oldValues, null, $holidayName);

        return response()->json(['message' => __('Holiday deleted successfully')] + $impacted);
    }

    /**
     * Late-declared holiday rule: nothing is silently moved or refunded —
     * owners are notified and decide. Meetings → the organizer; approved
     * leave → the employee (HR handles any day-restoration); shift
     * instances and attendance rows have no single owner, so they are
     * counted and returned for HR to review. Returns the flag counts.
     */
    private function notifyImpactedOwners(array $dates, string $change, string $holidayName): array
    {
        $meetings = \App\Models\HRMbot\Meeting::with('organizer')
            ->whereIn('meeting_date', $dates)
            ->whereNotIn('status', ['cancelled'])
            ->get();

        foreach ($meetings as $meeting) {
            $meeting->organizer?->notify(new \App\Notifications\HolidayImpactNotification(
                $holidayName,
                $meeting->meeting_date->toDateString(),
                $change,
                $meeting->title,
                $meeting->id,
                $meeting->company_id,
            ));
        }

        // A leave is affected iff it covers at least one changed date —
        // i.e. it overlaps the [min..max] window AND touches an edge date
        // or spans the whole window. The range check below catches both.
        $leave = \App\Models\HRMbot\LeaveRequest::with(['employee.user', 'leaveType:id,name'])
            ->where('status', 'approved')
            ->where('start_date', '<=', max($dates))
            ->where('end_date', '>=', min($dates))
            ->get()
            ->filter(fn ($r) => collect($dates)->contains(
                fn ($d) => $r->start_date->lte($d) && $r->end_date->gte($d)
            ));

        foreach ($leave as $request) {
            $request->employee?->user?->notify(new \App\Notifications\HolidayImpactNotification(
                $holidayName,
                $request->start_date->toDateString(),
                $change,
                ($request->leaveType->name ?? 'Leave') . " ({$request->start_date->toDateString()} → {$request->end_date->toDateString()})",
                $request->id,
                $request->company_id,
                'leave',
            ));
        }

        $shifts = \App\Models\HRMbot\ShiftInstance::whereIn('work_date', $dates)->count();

        return [
            'affected_meetings' => $meetings->count(),
            'affected_leave' => $leave->count(),
            'affected_shifts' => $shifts,
        ];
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
