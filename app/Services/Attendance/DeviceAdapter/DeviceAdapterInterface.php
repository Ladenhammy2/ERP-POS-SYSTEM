<?php

namespace App\Services\Attendance\DeviceAdapter;

use App\Models\HRMbot\AttendanceDevice;

interface DeviceAdapterInterface
{
    public function parseEvent(array $rawEvent): array;
    public function validateDevice(string $apiKey): ?AttendanceDevice;
}
