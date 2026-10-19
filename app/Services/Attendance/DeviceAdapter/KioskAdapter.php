<?php

namespace App\Services\Attendance\DeviceAdapter;

use App\Models\HRMbot\AttendanceDevice;

class KioskAdapter implements DeviceAdapterInterface
{
    public function parseEvent(array $rawEvent): array
    {
        return [
            'employee_id' => $rawEvent['pin'] ?? $rawEvent['employee_id'] ?? null,
            'event_type' => $rawEvent['event_type'] ?? 'CLOCK_IN',
            'event_time' => $rawEvent['punch_time'] ?? $rawEvent['timestamp'] ?? $rawEvent['event_time'] ?? $rawEvent['device_timestamp'] ?? null,
            'timezone' => $rawEvent['timezone'] ?? 'UTC',
            'verification_method' => 'PIN',
            'latitude' => $rawEvent['latitude'] ?? null,
            'longitude' => $rawEvent['longitude'] ?? null,
        ];
    }

    public function validateDevice(string $apiKey): ?AttendanceDevice
    {
        return AttendanceDevice::where('api_key', $apiKey)
            ->where('is_active', true)
            ->where('device_type', 'KIOSK')
            ->first();
    }
}
