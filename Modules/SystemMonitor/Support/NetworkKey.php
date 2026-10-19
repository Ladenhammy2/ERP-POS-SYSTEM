<?php

namespace Modules\SystemMonitor\Support;

/**
 * Collapses an IP address to the network it belongs to — "41.90.12.7"
 * → "41.90.0.0/16". Device trust judges "new location" per network so a
 * carrier rotating a phone through its address pool, or a router
 * renewing its lease, isn't reported as a sign-in from somewhere new.
 */
class NetworkKey
{
    public static function for(?string $ip, ?int $v4Prefix = null, ?int $v6Prefix = null): ?string
    {
        $bin = $ip ? @inet_pton($ip) : false;
        if ($bin === false) {
            return null;
        }

        $isV4 = strlen($bin) === 4;
        $prefix = $isV4
            ? ($v4Prefix ?? (int) config('systemmonitor.device_trust.ipv4_prefix', 16))
            : ($v6Prefix ?? (int) config('systemmonitor.device_trust.ipv6_prefix', 48));
        $bits = strlen($bin) * 8;
        $prefix = max(0, min($bits, $prefix));

        // Zero every bit past the prefix.
        $out = '';
        for ($i = 0; $i < strlen($bin); $i++) {
            $keep = max(0, min(8, $prefix - $i * 8));
            $mask = $keep === 0 ? 0 : (0xFF << (8 - $keep)) & 0xFF;
            $out .= chr(ord($bin[$i]) & $mask);
        }

        return inet_ntop($out).'/'.$prefix;
    }
}
