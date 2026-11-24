<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\AttendanceDevice;
use App\Models\HRMbot\AuditLog;
use App\Support\BranchScope;
use App\Services\Attendance\DeviceEventIngestor;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Support\TableParams;

class DeviceEventController extends Controller
{
    use ExportsTable, SortsTable;

    public function ingest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'api_key' => ['nullable', 'string', 'max:255'],
            'device_type' => ['required', 'in:BIOMETRIC,RFID,KIOSK'],
            'events' => ['required', 'array', 'max:2000'],
            'events.*.employee_id' => ['required'],
            'events.*.event_type' => ['nullable', 'in:CLOCK_IN,BREAK_START,BREAK_END,CLOCK_OUT'],
        ]);

        // _device_id is trusted only when device.auth minted it from an
        // X-Device-Key. Session users pass that middleware untouched, so a
        // client-supplied _device_id would let them pick any tenant's device
        // (and write punches into that company) — they must prove the device
        // with its api_key instead.
        $ingestor = app(DeviceEventIngestor::class);
        $result = $ingestor->ingestBatch([
            ...$validated,
            '_device_id' => Auth::check() ? null : $request->input('_device_id'),
        ], $request->ip());

        return response()->json([
            'message' => __('Ingest completed: :p1 ingested, :p2 rejected', ['p1' => $result['ingested'], 'p2' => $result['rejected']]),
            ...$result,
        ]);
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = AttendanceDevice::with('location')
            ->select('attendance_devices.*')
            ->leftJoin('attendance_locations', 'attendance_locations.id', '=', 'attendance_devices.location_id');

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('attendance_devices.name', 'like', "%{$search}%")
                    ->orWhere('attendance_devices.device_type', 'like', "%{$search}%")
                    ->orWhere('attendance_devices.serial_number', 'like', "%{$search}%")
                    ->orWhere('attendance_locations.name', 'like', "%{$search}%");
            });
        }

        if ($request->filled('device_type')) {
            $query->where('attendance_devices.device_type', $request->input('device_type'));
        }

        if ($request->filled('location_id')) {
            $query->where('attendance_devices.location_id', $request->integer('location_id'));
        }

        if ($request->filled('is_active')) {
            $query->where('attendance_devices.is_active', $request->boolean('is_active'));
        }

        $this->applySort($query, $request, [
            'name' => 'attendance_devices.name',
            'device_type' => 'attendance_devices.device_type',
            'serial_number' => 'attendance_devices.serial_number',
            'location' => 'attendance_locations.name',
            'last_seen_at' => 'attendance_devices.last_seen_at',
            'is_active' => 'attendance_devices.is_active',
        ], 'attendance_devices.name', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'attendance-devices', 'Attendance Devices')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'value' => fn($row) => $row->name],
            ['name' => 'device_type', 'label' => __('Type'), 'value' => fn($row) => $row->device_type],
            ['name' => 'serial_number', 'label' => __('Serial'), 'value' => fn($row) => $row->serial_number],
            ['name' => 'location', 'label' => __('Location'), 'value' => fn($row) => $row->location?->name],
            ['name' => 'last_seen_at', 'label' => __('Last Seen'), 'value' => fn($row) => $row->last_seen_at, 'format' => 'datetime'],
            ['name' => 'is_active', 'label' => __('Status'), 'value' => fn($row) => $row->is_active ? 'Active' : 'Inactive'],
        ];
    }

    public function store(Request $request): JsonResponse
    {
        // A device mints an API key that can punch attendance for anyone —
        // provisioning keys is a company-level security act.
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'device_type' => ['required', 'in:BIOMETRIC,RFID,NFC,KIOSK,PIN_PAD'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'location_id' => ['nullable', \App\Support\TenantRule::existsForBranch('attendance_locations')],
            'is_active' => ['boolean'],
        ]);

        $validated['api_key'] = Str::random(60);

        $device = DB::transaction(function () use ($validated) {
            $device = AttendanceDevice::create(array_merge($validated, ['branch_id' => null]));
            $this->logAudit('created', $device, null, $device->getAttributes());
            return $device;
        });
        $device->load('location');

        return response()->json([
            'message' => __('Device registered successfully'),
            'data' => $device,
            // Shown once — api_key is hidden from every other response.
            'api_key' => $validated['api_key'],
        ], 201);
    }

    public function regenerateKey(AttendanceDevice $attendanceDevice): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $apiKey = Str::random(60);
        DB::transaction(function () use ($attendanceDevice, $apiKey) {
            $attendanceDevice->update(['api_key' => $apiKey]);
            $this->logAudit('key_regenerated', $attendanceDevice, null, null,
                null, "Regenerated API key for device \"{$attendanceDevice->name}\"");
        });

        return response()->json([
            'message' => __('Device key regenerated — update the device configuration; the previous key is now invalid.'),
            'api_key' => $apiKey,
        ]);
    }

    public function update(Request $request, AttendanceDevice $attendanceDevice): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'device_type' => ['required', 'in:BIOMETRIC,RFID,NFC,KIOSK,PIN_PAD'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'location_id' => ['nullable', \App\Support\TenantRule::existsForBranch('attendance_locations')],
            'is_active' => ['boolean'],
        ]);

        DB::transaction(function () use ($validated, $attendanceDevice) {
            $oldValues = $attendanceDevice->getAttributes();
            $attendanceDevice->update($validated);
            $this->logAudit('updated', $attendanceDevice, $oldValues, $attendanceDevice->fresh()->getAttributes());
        });
        $attendanceDevice->load('location');

        return response()->json([
            'message' => __('Device updated successfully'),
            'data' => $attendanceDevice->fresh(),
        ]);
    }

    public function destroy(AttendanceDevice $attendanceDevice): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        DB::transaction(function () use ($attendanceDevice) {
            $oldValues = $attendanceDevice->getAttributes();
            $attendanceDevice->delete();
            $this->logAudit('deleted', null, $oldValues, null, $attendanceDevice->name,
                "Deleted attendance device \"{$attendanceDevice->name}\"");
        });

        return response()->json(['message' => __('Device deleted successfully')]);
    }

    public function heartbeat(AttendanceDevice $attendanceDevice): JsonResponse
    {
        $attendanceDevice->update(['last_seen_at' => now()]);

        return response()->json(['message' => __('Heartbeat received')]);
    }

    private function logAudit(string $action, ?AttendanceDevice $device, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $description = null): void
    {
        $name = $device?->name ?? $subjectName;

        AuditLog::create([
            'company_id' => $device?->company_id ?? session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'attendance_device',
            'action' => $action,
            'subject_type' => 'AttendanceDevice',
            'subject_id' => $device?->id,
            'subject_name' => $name,
            'description' => $description ?? match ($action) {
                'created' => "Registered attendance device \"{$name}\"",
                'updated' => "Updated attendance device \"{$name}\"",
                default => "{$action} attendance device \"{$name}\"",
            },
            'old_values' => $this->maskSecrets($oldValues),
            'new_values' => $this->maskSecrets($newValues),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function maskSecrets(?array $values): ?array
    {
        return $values === null ? null : Arr::except($values, ['api_key']);
    }
}
