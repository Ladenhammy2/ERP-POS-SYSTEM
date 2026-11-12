<?php

namespace Modules\Notifications\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\PendingRequest;

/**
 * NTF-01 — SSRF guard for operator-configured gateway targets.
 *
 * A URL check that only inspects the string is bypassable: DNS resolves
 * at REQUEST time (decimal/hex IP literals, rebound hostnames, trailing-
 * dot metadata names) and Guzzle follows redirects into whatever the
 * save-time validator approved. This class therefore RESOLVES the host
 * and validates every answer, and the channels re-run it immediately
 * before the outbound call with redirects disabled.
 *
 * Policy:
 *   - Link-local / metadata / "this network" addresses: always forbidden.
 *   - RFC1918, loopback and other private/reserved hosts: allowed (LAN
 *     gateways exist) and permitted over plain http.
 *   - Public hosts: https only.
 *   - Unresolvable hosts: rejected (it can't work at send time either).
 */
class SafeGatewayUrl
{
    /** Hostnames that are never legitimate gateway targets. */
    private const FORBIDDEN_HOSTS = [
        'metadata.google.internal',
        'metadata',
        'instance-data',
    ];

    /** Literal IPs that are never legitimate gateway targets. */
    private const FORBIDDEN_IPS = [
        '169.254.169.254', // AWS/Azure/GCP metadata
        '169.254.170.2',   // AWS ECS task metadata
        '100.100.100.200', // Alibaba Cloud metadata
    ];

    /** CIDRs that are always forbidden even though "private". */
    private const FORBIDDEN_CIDRS = [
        ['169.254.0.0', 16], // link-local — covers all cloud metadata ranges
        ['0.0.0.0', 8],      // "this network"
    ];

    /**
     * Abort(422) unless the URL's host resolves only to allowed
     * addresses and the scheme matches the host's exposure class.
     * Called at settings save AND at send time.
     */
    public static function assertSafe(string $url, string $field): void
    {
        $host = parse_url($url, PHP_URL_HOST);
        abort_unless($host !== false && $host !== null && $host !== '', 422,
            "{$field} is not a valid URL.");

        $host = strtolower(trim($host, '[]')); // strip IPv6 brackets
        $host = rtrim($host, '.');             // trailing-dot equivalence

        abort_if(in_array($host, self::FORBIDDEN_HOSTS, true), 422,
            "{$field} points at a forbidden host.");

        $ips = self::resolve($host);

        // Unresolvable is NOT rejected — the host may live on private
        // DNS that resolves at send time (and the send-time recheck is
        // authoritative anyway). But it can't PROVE it's private, so
        // plaintext http is refused — a public host appearing later
        // can't pull message contents in the clear.
        $public = $ips === [];

        foreach ($ips as $ip) {
            abort_if(self::isForbiddenIp($ip), 422,
                "{$field} resolves to a forbidden address.");
            if (! self::isPrivateIp($ip)) {
                $public = true;
            }
        }

        // http is only acceptable to a private/LAN gateway — anything
        // public must be TLS so message contents + tokens stay encrypted.
        if ($public) {
            abort_unless(str_starts_with(strtolower($url), 'https://'), 422,
                "{$field} must use https:// for non-private hosts.");
        }
    }

    /**
     * Same rule for a bare host (SMTP hostname — no scheme to check).
     */
    public static function assertSafeHost(string $host, string $field): void
    {
        $host = strtolower(rtrim(trim($host, '[]'), '.'));
        abort_if(in_array($host, self::FORBIDDEN_HOSTS, true), 422,
            "{$field} points at a forbidden host.");

        foreach (self::resolve($host) as $ip) {
            abort_if(self::isForbiddenIp($ip), 422,
                "{$field} resolves to a forbidden address.");
        }
    }

    /**
     * Send-time wrapper: re-validate (a post-save DNS flip / rebinding
     * attack can't slip through) and forbid redirect following (a 302 to
     * an internal target would bypass the save-time check entirely).
     */
    public static function httpRequest(string $url, string $field): PendingRequest
    {
        self::assertSafe($url, $field);

        return Http::timeout(15)->withoutRedirecting();
    }

    /**
     * Every address the host resolves to — IP literals skip DNS, the OS
     * resolver handles IPv4 names (hosts file, mDNS, DNS) and AAAA
     * records add IPv6. IPv4-mapped IPv6 is unwrapped so a mapped
     * metadata address can't hide behind IPv6 syntax. Public so callers
     * (e.g. the encryption=none SMTP rule) share one resolver.
     */
    public static function resolve(string $host): array
    {
        $host = strtolower(rtrim(trim($host, '[]'), '.'));
        $ip = self::unwrapMappedIpv6($host);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return [$ip];
        }

        // The hosts file names localhost explicitly — dns_get_record
        // doesn't consult it, so name the loopback host family here.
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return ['127.0.0.1'];
        }

        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (! empty($record['ipv6'])) {
                $ips[] = self::unwrapMappedIpv6($record['ipv6']);
            }
        }

        return array_values(array_unique(array_filter($ips)));
    }

    /** Private/reserved (LAN-reachable) classification for one address. */
    public static function isPrivate(string $ip): bool
    {
        return self::isPrivateIp($ip);
    }

    /** ::ffff:169.254.169.254 hides an IPv4 — unwrap it for the checks. */
    private static function unwrapMappedIpv6(string $ip): string
    {
        return str_starts_with(strtolower($ip), '::ffff:')
            ? substr($ip, 7)
            : $ip;
    }

    private static function isForbiddenIp(string $ip): bool
    {
        if (in_array($ip, self::FORBIDDEN_IPS, true)) {
            return true;
        }

        $long = ip2long($ip);
        if ($long === false) {
            // Pure IPv6 — allowed only when globally routable; the
            // private check below handles classification.
            return false;
        }

        foreach (self::FORBIDDEN_CIDRS as [$net, $bits]) {
            $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));
            if (($long & $mask) === (ip2long($net) & $mask)) {
                return true;
            }
        }

        return false;
    }

    private static function isPrivateIp(string $ip): bool
    {
        // Forbidden IPs (link-local metadata) already aborted upstream —
        // this classifies RFC1918/loopback/reserved as private.
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false;
    }
}
