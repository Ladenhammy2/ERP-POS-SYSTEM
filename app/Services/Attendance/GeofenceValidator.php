<?php

namespace App\Services\Attendance;

use App\Models\HRMbot\AttendanceLocation;

class GeofenceValidator
{
    public function validate(float $latitude, float $longitude, ?int $locationId = null, ?int $companyId = null): array
    {
        $query = AttendanceLocation::query();
        // Session-less contexts (device ingest, console jobs) get an explicit
        // company filter — the global scopes would otherwise see no session.
        if ($companyId) {
            $query->withoutGlobalScopes()->where('company_id', $companyId);
        }

        if ($locationId) {
            $location = (clone $query)->find($locationId);
            if (!$location || !$location->is_active) {
                return ['valid' => false, 'distance_meters' => null, 'location' => null];
            }

            $distance = $this->haversineDistance(
                $latitude,
                $longitude,
                (float) $location->latitude,
                (float) $location->longitude
            );

            return [
                'valid' => $distance <= $location->geofence_radius_meters,
                'distance_meters' => round($distance, 2),
                'location' => $location,
            ];
        }

        $locations = $query->where('is_active', true)->get();
        foreach ($locations as $loc) {
            $distance = $this->haversineDistance(
                $latitude,
                $longitude,
                (float) $loc->latitude,
                (float) $loc->longitude
            );

            if ($distance <= $loc->geofence_radius_meters) {
                return [
                    'valid' => true,
                    'distance_meters' => round($distance, 2),
                    'location' => $loc,
                ];
            }
        }

        return ['valid' => false, 'distance_meters' => null, 'location' => null];
    }

    private function haversineDistance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371000;

        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($dLon / 2) * sin($dLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }
}
