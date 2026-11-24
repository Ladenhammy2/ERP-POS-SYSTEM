<?php

namespace Modules\Notifications\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Firebase Cloud Messaging (HTTP v1) sender.
 *
 * Authenticates with a Google service-account key: a self-signed RS256 JWT is
 * exchanged for a 1-hour OAuth access token (cached). The key file lives
 * outside the web root (config notifications.fcm.credentials) and never
 * reaches the client — the mobile app only ever holds its own device token.
 */
class FcmClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const CACHE_KEY = 'ntf:fcm:access_token';

    public static function configured(): bool
    {
        return self::credentials() !== null;
    }

    /**
     * @throws FcmInvalidTokenException  the device token is dead — drop it
     * @throws \RuntimeException         transport/auth/config failure
     */
    public function send(string $token, string $title, string $body, array $data = []): void
    {
        $creds = self::credentials() ?? throw new \RuntimeException(__('Push is not configured — FCM service-account credentials are missing.'));

        $message = [
            'token' => $token,
            'notification' => ['title' => $title, 'body' => $body],
            // FCM data values must be strings; an empty map must encode as {} not [].
            'data' => (object) array_map('strval', array_filter($data, fn ($v) => $v !== null)),
            'android' => [
                'priority' => 'HIGH',
                'notification' => [
                    'channel_id' => config('notifications.fcm.android_channel', 'sehacore_alerts'),
                    'icon' => 'ic_stat_notify',
                    'color' => '#4F46E5',
                    'sound' => 'default',
                    // Business figures stay off the lock screen unless the
                    // user's own settings reveal private content.
                    'visibility' => 'PRIVATE',
                ],
            ],
        ];

        $response = Http::withToken($this->accessToken($creds))
            ->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$creds['project_id']}/messages:send", ['message' => $message]);

        if ($response->successful()) {
            return;
        }

        $error = $response->json('error') ?? [];
        $codes = collect($error['details'] ?? [])->pluck('errorCode')->filter()->all();

        if ($response->status() === 401) {
            Cache::forget(self::CACHE_KEY);
        }

        if (in_array('UNREGISTERED', $codes, true) || $response->status() === 404
            || (($error['status'] ?? null) === 'INVALID_ARGUMENT' && str_contains((string) ($error['message'] ?? ''), 'token'))) {
            throw new FcmInvalidTokenException(__('Device token is no longer registered.'));
        }

        throw new \RuntimeException(__('FCM error :status: :detail', ['status' => $response->status(), 'detail' => ($error['status'] ?? '') . ' ' . substr((string) ($error['message'] ?? $response->body()), 0, 300)]));
    }

    private function accessToken(array $creds): string
    {
        return Cache::remember(self::CACHE_KEY, 3300, function () use ($creds) {
            $now = time();
            $segments = [
                self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
                self::b64(json_encode([
                    'iss' => $creds['client_email'],
                    'scope' => self::SCOPE,
                    'aud' => $creds['token_uri'],
                    'iat' => $now,
                    'exp' => $now + 3600,
                ])),
            ];

            if (! openssl_sign(implode('.', $segments), $signature, $creds['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException(__('FCM: could not sign the service-account assertion.'));
            }
            $segments[] = self::b64($signature);

            $response = Http::asForm()->timeout(10)->post($creds['token_uri'], [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => implode('.', $segments),
            ]);

            if (! $response->successful() || ! $response->json('access_token')) {
                throw new \RuntimeException(__('FCM: OAuth token exchange failed (:status).', ['status' => $response->status()]));
            }

            return $response->json('access_token');
        });
    }

    /** @return array{project_id:string,client_email:string,private_key:string,token_uri:string}|null */
    private static function credentials(): ?array
    {
        $path = config('notifications.fcm.credentials');
        if (! $path) {
            return null;
        }
        if (! str_starts_with($path, '/') && ! preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            $path = base_path($path);
        }
        if (! is_file($path)) {
            return null;
        }

        $json = json_decode((string) file_get_contents($path), true);
        if (! is_array($json) || ($json['type'] ?? null) !== 'service_account'
            || empty($json['project_id']) || empty($json['client_email']) || empty($json['private_key'])) {
            return null;
        }

        return [
            'project_id' => $json['project_id'],
            'client_email' => $json['client_email'],
            'private_key' => $json['private_key'],
            'token_uri' => $json['token_uri'] ?? 'https://oauth2.googleapis.com/token',
        ];
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
