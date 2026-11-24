<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\AttendanceLocation;
use App\Models\HRMbot\AuditLog;
use App\Support\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class AttendanceLocationController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = AttendanceLocation::query();
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('address', 'like', "%{$search}%")
                    ->orWhere('latitude', 'like', "%{$search}%")
                    ->orWhere('longitude', 'like', "%{$search}%");
            });
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $this->applySort($query, $request, [
            'name' => 'attendance_locations.name',
            'address' => 'attendance_locations.address',
            'latitude' => 'attendance_locations.latitude',
            'longitude' => 'attendance_locations.longitude',
            'geofence_radius_meters' => 'attendance_locations.geofence_radius_meters',
            'is_active' => 'attendance_locations.is_active',
        ], 'attendance_locations.name', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'attendance-locations', 'Attendance Locations')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'value' => fn($row) => $row->name],
            ['name' => 'address', 'label' => __('Address'), 'value' => fn($row) => $row->address],
            ['name' => 'latitude', 'label' => __('Latitude'), 'value' => fn($row) => $row->latitude],
            ['name' => 'longitude', 'label' => __('Longitude'), 'value' => fn($row) => $row->longitude],
            ['name' => 'geofence_radius_meters', 'label' => __('Radius (m)'), 'value' => fn($row) => $row->geofence_radius_meters],
            ['name' => 'is_active', 'label' => __('Status'), 'value' => fn($row) => $row->is_active ? 'Active' : 'Inactive'],
        ];
    }

    /**
     * Lightweight search endpoint for autocomplete dropdowns.
     */
    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        $query = AttendanceLocation::query();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
            });
        }

        $locations = $query->orderBy('name')->limit($limit)->get(['id', 'name', 'address']);

        return response()->json(['data' => $locations]);
    }

    public function show(AttendanceLocation $location): JsonResponse
    {
        return response()->json(['data' => $location]);
    }

    public function store(Request $request): JsonResponse
    {
        // Geofence locations are company-level config — restricted holders
        // read but never mutate them.
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'geofence_radius_meters' => ['integer', 'min:10', 'max:10000'],
            'is_active' => ['boolean'],
        ]);

        $location = DB::transaction(function () use ($validated) {
            $location = AttendanceLocation::create(array_merge($validated, ['branch_id' => null]));
            $this->logAudit('created', $location, null, $location->getAttributes());
            return $location;
        });

        return response()->json([
            'message' => __('Location created successfully'),
            'data' => $location,
        ], 201);
    }

    public function update(Request $request, AttendanceLocation $location): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'geofence_radius_meters' => ['integer', 'min:10', 'max:10000'],
            'is_active' => ['boolean'],
        ]);

        DB::transaction(function () use ($validated, $location) {
            $oldValues = $location->getAttributes();
            $location->update($validated);
            $this->logAudit('updated', $location, $oldValues, $location->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Location updated successfully'),
            'data' => $location->fresh(),
        ]);
    }

    public function destroy(AttendanceLocation $location): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        DB::transaction(function () use ($location) {
            $oldValues = $location->getAttributes();
            $location->delete();
            $this->logAudit('deleted', null, $oldValues, null, $location->name,
                "Deleted attendance location \"{$location->name}\"");
        });

        return response()->json(['message' => __('Location deleted successfully')]);
    }

    private function logAudit(string $action, ?AttendanceLocation $location, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $description = null): void
    {
        $name = $location?->name ?? $subjectName;

        AuditLog::create([
            'company_id' => $location?->company_id ?? session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'attendance_location',
            'action' => $action,
            'subject_type' => 'AttendanceLocation',
            'subject_id' => $location?->id,
            'subject_name' => $name,
            'description' => $description ?? match ($action) {
                'created' => "Created attendance location \"{$name}\"",
                'updated' => "Updated attendance location \"{$name}\"",
                default => "{$action} attendance location \"{$name}\"",
            },
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
