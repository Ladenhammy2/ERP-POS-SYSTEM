<?php

namespace App\Services\Attendance\DeviceAdapter;

use App\Models\HRMbot\AttendanceDevice;

class BiometricAdapter implements DeviceAdapterInterface
{
    public function parseEvent(array $rawEvent): array
    {
        return [
            'employee_id' => $rawEvent['user_id'] ?? $rawEvent['employee_id'] ?? null,
            'event_type' => $this->mapEventType($rawEvent['punch_type'] ?? $rawEvent['event_type'] ?? 'CLOCK_IN'),
            'event_time' => $rawEvent['punch_time'] ?? $rawEvent['timestamp'] ?? $rawEvent['event_time'] ?? $rawEvent['device_timestamp'] ?? null,
            'timezone' => $rawEvent['timezone'] ?? 'UTC',
            'verification_method' => 'FINGERPRINT',
            'latitude' => $rawEvent['latitude'] ?? null,
            'longitude' => $rawEvent['longitude'] ?? null,
        ];
    }

    public function validateDevice(string $apiKey): ?AttendanceDevice
    {
        return AttendanceDevice::where('api_key', $apiKey)
            ->where('is_active', true)
            ->where('device_type', 'BIOMETRIC')
            ->first();
    }

    private function mapEventType(string $type): string
    {
        return match (strtoupper($type)) {
            'IN', 'CHECK_IN', 'CLOCK_IN' => 'CLOCK_IN',
            'OUT', 'CHECK_OUT', 'CLOCK_OUT' => 'CLOCK_OUT',
            'BREAK_IN', 'BREAK_START' => 'BREAK_START',
            'BREAK_OUT', 'BREAK_END' => 'BREAK_END',
            default => 'CLOCK_IN',
        };
    }
}
