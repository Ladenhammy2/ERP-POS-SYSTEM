<?php

namespace App\Services\Attendance;

use App\Jobs\CalculateAttendanceJob;
use App\Models\HRMbot\AttendanceDevice;
use App\Models\HRMbot\AttendanceEvent;
use App\Models\HRMbot\Employee;
use App\Services\Attendance\DeviceAdapter\BiometricAdapter;
use App\Services\Attendance\DeviceAdapter\KioskAdapter;
use App\Services\Attendance\DeviceAdapter\RFIDAdapter;

class DeviceEventIngestor
{
    private array $adapters = [];

    public function __construct()
    {
        $this->adapters = [
            'BIOMETRIC' => new BiometricAdapter(),
            'RFID' => new RFIDAdapter(),
            'KIOSK' => new KioskAdapter(),
        ];
    }

    public function ingestBatch(array $payload, ?string $ipAddress = null): array
    {
        $apiKey = $payload['api_key'] ?? '';
        $events = $payload['events'] ?? [];

        // device.auth already validated an X-Device-Key header — the payload
        // api_key is only needed on the session-auth path.
        $device = null;
        if (!empty($payload['_device_id'])) {
            $device = AttendanceDevice::withoutGlobalScopes()
                ->where('id', $payload['_device_id'])
                ->where('is_active', true)
                ->first();
        }
        if (!$device && $apiKey !== '') {
            $device = AttendanceDevice::withoutGlobalScopes()
                ->where('api_key', $apiKey)
                ->where('is_active', true)
                ->first();
        }

        if (!$device) {
            return ['ingested' => 0, 'rejected' => count($events), 'errors' => ['Invalid device API key']];
        }

        $deviceType = $payload['device_type'] ?? $device->device_type;
        if ($deviceType !== $device->device_type) {
            return ['ingested' => 0, 'rejected' => count($events), 'errors' => ['Device type does not match the authenticated device']];
        }

        $adapter = $this->adapters[$deviceType] ?? null;
        if (!$adapter) {
            return ['ingested' => 0, 'rejected' => count($events), 'errors' => ['Unsupported device type']];
        }

        $device->update(['last_seen_at' => now()]);

        $ingested = 0;
        $rejected = 0;
        $errors = [];
        $timestampPolicy = app(PunchTimestampPolicy::class);

        foreach ($events as $rawEvent) {
            try {
                $parsed = $adapter->parseEvent($rawEvent);

                if (empty($parsed['employee_id'])) {
                    $rejected++;
                    $errors[] = 'Missing employee identifier';
                    continue;
                }

                // The employee must belong to the device's company — a stray
                // id can't write punches into another tenant.
                $employee = Employee::withoutGlobalScopes()
                    ->where('company_id', $device->company_id)
                    ->find($parsed['employee_id']);
                if (!$employee) {
                    $rejected++;
                    $errors[] = 'Unknown employee for this device';
                    continue;
                }

                // The device's own clock stamps the punch; only absent
                // timestamps fall back to server time.
                $occurredAt = now();
                if (!empty($parsed['event_time'])) {
                    $occurredAt = $timestampPolicy->sanitize($parsed['event_time']);
                }

                $event = AttendanceEvent::create([
                    'company_id' => $device->company_id,
                    // Employee-owned row — the punch lives at the
                    // employee's branch, not the device/session context.
                    'branch_id' => $employee->branch_id,
                    'employee_id' => $employee->id,
                    'event_type' => $parsed['event_type'],
                    'event_time' => $occurredAt,
                    'timezone' => $parsed['timezone'],
                    'source' => $this->sourceFor($device->device_type),
                    'device_id' => $device->id,
                    'location_id' => $device->location_id,
                    'latitude' => $parsed['latitude'] ?? null,
                    'longitude' => $parsed['longitude'] ?? null,
                    'verification_method' => $parsed['verification_method'] ?? null,
                    'ip_address' => $ipAddress,
                ]);

                CalculateAttendanceJob::dispatch($employee->id, $occurredAt->toDateString());

                $ingested++;
            } catch (\Exception $e) {
                $rejected++;
                $errors[] = $e->getMessage();
            }
        }

        return [
            'ingested' => $ingested,
            'rejected' => $rejected,
            'errors' => $errors,
        ];
    }

    private function sourceFor(string $deviceType): string
    {
        return match ($deviceType) {
            'BIOMETRIC' => 'BIOMETRIC',
            'RFID' => 'RFID',
            'KIOSK' => 'KIOSK',
            default => 'MANUAL',
        };
    }
}
