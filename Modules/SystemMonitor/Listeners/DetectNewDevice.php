<?php

namespace Modules\SystemMonitor\Listeners;

use App\Models\HRMbot\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\SystemMonitor\Models\SystemAlert;
use Modules\SystemMonitor\Services\ProbeService;
use Modules\SystemMonitor\Support\NetworkKey;

/**
 * Device trust — fires on every successful Auth::attempt via the Login
 * event (registered in the provider, so it vanishes with the module).
 *
 * Each user's known devices live in sm_known_devices, keyed by a
 * NORMALIZED signature — sha1("browser|os") — not the raw user agent,
 * so a browser auto-update doesn't masquerade as a new machine. The
 * first-ever login records the baseline silently; after that:
 *
 *  - unknown signature  → `login_new_device` audit + new_device alert
 *  - never-seen NETWORK → `login_new_ip` audit + new_ip alert
 *
 * "New location" is judged against every network the user has signed in
 * from (sm_known_networks, IPv4 /16 · IPv6 /48), not the exact IP — a
 * phone switching Wi-Fi ↔ mobile data alerts at most once per network.
 * Phones skip the network alert entirely unless mobile_ip_alerts is on;
 * their networks are still recorded.
 *
 * The audit row is what notifies — SecurityAlertMap's AuditLog::created
 * hook dispatches the Notifications module's security_alert trigger.
 * Everything is try/catch'd: detection must never break a sign-in.
 */
class DetectNewDevice
{
    public function handle(Login $event): void
    {
        try {
            $cfg = config('systemmonitor.device_trust', []);
            if (! ($cfg['enabled'] ?? true)) {
                return;
            }

            $user = $event->user;
            if (! $user instanceof User || ! $user->id) {
                return;
            }
            // Auth::attempt fires Login before the login route's
            // deactivated-account gate — a refused sign-in shouldn't
            // learn the device as "known".
            if (($user->status ?? 'active') !== 'active') {
                return;
            }

            $req = request();
            $session = $req->hasSession() ? $req->session() : null;
            // Impersonated sessions are admin action, not the user's.
            if ($session?->has('impersonator_id')) {
                return;
            }

            $ip = substr((string) ($req->ip() ?? ''), 0, 45) ?: null;
            $rawAgent = substr((string) ($req->userAgent() ?? ''), 0, 255);
            $parsed = app(ProbeService::class)->parseAgent($rawAgent);
            $label = trim(($parsed['browser'] ?? 'Unknown') . ' on ' . ($parsed['os'] ?? 'Unknown'));
            $hash = sha1(strtolower($label));
            $isMobile = in_array($parsed['os'] ?? null, ['Android', 'iOS'], true);
            $network = NetworkKey::for($ip);
            $companyId = $session?->get('current_company_id')
                ?: $user->accessibleCompanies()->first()?->id;
            $now = now();

            DB::transaction(function () use ($user, $companyId, $req, $ip, $rawAgent, $label, $hash, $isMobile, $network, $now, $cfg) {
                $devices = DB::table('sm_known_devices')->where('user_id', $user->id);
                $hadAny = (clone $devices)->exists();
                $deviceKnown = (clone $devices)->where('agent_hash', $hash)->exists();

                $networks = DB::table('sm_known_networks')->where('user_id', $user->id);
                $hadAnyNetwork = (clone $networks)->exists();
                $networkKnown = $network !== null && (clone $networks)->where('network', $network)->exists();
                if ($network !== null) {
                    $this->rememberNetwork($user->id, $network, $ip, $networkKnown, $now);
                }

                if ($deviceKnown) {
                    (clone $devices)->where('agent_hash', $hash)->update([
                        'last_seen_at' => $now,
                        'ip_address' => $ip,
                        'company_id' => $companyId,
                        'user_agent' => $rawAgent,
                    ]);
                } else {
                    try {
                        DB::table('sm_known_devices')->insert([
                            'user_id' => $user->id,
                            'company_id' => $companyId,
                            'ip_address' => $ip,
                            'agent_hash' => $hash,
                            'agent_label' => $label,
                            'user_agent' => $rawAgent,
                            'first_seen_at' => $now,
                            'last_seen_at' => $now,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    } catch (\Illuminate\Database\QueryException $e) {
                        // Double-submit race on a brand-new device —
                        // the unique (user_id, agent_hash) index decides.
                    }
                }

                if (! $hadAny) {
                    return; // first-ever login records the baseline silently
                }

                if (! $deviceKnown) {
                    $this->flag($user, $companyId, $req,
                        'login_new_device', 'new_device', 'warning',
                        __('Sign-in for ":name" from a new device (:device)', ['name' => $user->name, 'device' => $label]),
                        "u{$user->id}:d:{$hash}",
                        ['user_id' => $user->id, 'device' => $label, 'ip' => $ip]);
                }

                // A user's first recorded network is a baseline too (e.g. a
                // user whose device rows predate network tracking).
                $networkAlerts = ($cfg['ip_alerts'] ?? true)
                    && (! $isMobile || ($cfg['mobile_ip_alerts'] ?? false));
                if ($network !== null && $hadAnyNetwork && ! $networkKnown && $networkAlerts) {
                    $this->flag($user, $companyId, $req,
                        'login_new_ip', 'new_ip', 'info',
                        __('Sign-in for ":name" from a new network (:ip, :network)', ['name' => $user->name, 'ip' => $ip, 'network' => $network]),
                        "u{$user->id}:net:{$network}",
                        ['user_id' => $user->id, 'ip' => $ip, 'network' => $network, 'device' => $label]);
                }
            });
        } catch (\Throwable $e) {
            report($e); // monitoring must never break the login request
        }
    }

    /** Record (or refresh) one of the user's sign-in networks. */
    private function rememberNetwork(int $userId, string $network, ?string $ip, bool $known, $now): void
    {
        if ($known) {
            DB::table('sm_known_networks')->where('user_id', $userId)->where('network', $network)
                ->update(['last_ip' => $ip, 'last_seen_at' => $now, 'updated_at' => $now]);

            return;
        }

        // insertOrIgnore — the unique (user_id, network) index settles a
        // double-submit race without failing the sign-in.
        DB::table('sm_known_networks')->insertOrIgnore([
            'user_id' => $userId,
            'network' => $network,
            'last_ip' => $ip,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Raise the dedupe-keyed alert row, then the auth audit row — the
     * existing SecurityAlertMap bridge turns the audit into the
     * notification, so the module doesn't touch the dispatcher itself.
     */
    private function flag(User $user, ?int $companyId, Request $req, string $auditAction, string $rule, string $severity, string $message, string $dedupeKey, array $context): void
    {
        SystemAlert::raise($rule, $companyId, $severity, $message, $context, $dedupeKey);

        // audit_logs.company_id is NOT NULL — with no resolvable tenant
        // the alert row still stands (superadmin view), just unaudited.
        if (! $companyId) {
            return;
        }

        AuditLog::create([
            'company_id' => $companyId,
            'user_id' => $user->id,
            'module' => 'auth',
            'action' => $auditAction,
            'subject_type' => 'User',
            'subject_id' => $user->id,
            'subject_name' => $user->name,
            'description' => $message,
            'old_values' => null,
            'new_values' => null,
            'ip_address' => $req->ip(),
            'user_agent' => $req->userAgent(),
        ]);
    }
}
