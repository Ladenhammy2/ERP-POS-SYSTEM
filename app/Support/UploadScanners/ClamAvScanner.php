<?php

namespace App\Support\UploadScanners;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * ClamAV upload scanner — speaks clamd's INSTREAM protocol over a raw
 * TCP socket (no extension required):
 *
 *   → "zINSTREAM\0"
 *   → (4-byte big-endian length + chunk bytes)×N
 *   → 4-byte zero
 *   ← "stream: OK" | "stream: {signature} FOUND" | "...ERROR"
 *
 * Enable via env:  UPLOAD_SCANNER=\App\Support\UploadScanners\ClamAvScanner
 *                  CLAMAV_HOST=127.0.0.1  CLAMAV_PORT=3310  CLAMAV_TIMEOUT=15
 *
 * Failure posture is FAIL CLOSED — when the daemon is unreachable or
 * answers garbage the upload is refused (503), never silently trusted.
 * A positive hit refuses the file (422) without naming the signature —
 * the detection detail lands in the server log, not the attacker's
 * response.
 */
final class ClamAvScanner
{
    private const CHUNK = 8192;

    public function scan(string $path): void
    {
        $host = (string) env('CLAMAV_HOST', '127.0.0.1');
        $port = (int) env('CLAMAV_PORT', 3310);
        $timeout = max(1, (int) env('CLAMAV_TIMEOUT', 15));

        $socket = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if (! is_resource($socket)) {
            $this->unavailable("clamd unreachable at {$host}:{$port} ({$errstr})");
        }

        stream_set_timeout($socket, $timeout);
        $source = fopen($path, 'rb');
        if (! is_resource($source)) {
            fclose($socket);
            $this->unavailable("cannot read {$path} for scanning");
        }

        try {
            fwrite($socket, "zINSTREAM\0");
            while (! feof($source)) {
                $chunk = fread($source, self::CHUNK);
                if ($chunk === false) {
                    $this->unavailable('read failure mid-scan');
                }
                if ($chunk === '') {
                    continue;
                }
                fwrite($socket, pack('N', strlen($chunk)) . $chunk);
            }
            fwrite($socket, pack('N', 0)); // end-of-stream marker

            $reply = fgets($socket);
            try {
                $signature = self::parseReply($reply === false ? null : $reply);
            } catch (RuntimeException $e) {
                $this->unavailable($e->getMessage());
            }
        } finally {
            fclose($source);
            fclose($socket);
        }

        if ($signature !== null) {
            Log::channel('security')->warning('upload rejected by malware scanner', [
                'signature' => $signature,
                'file' => basename($path),
                'sha256' => @hash_file('sha256', $path) ?: null,
                'user' => auth()->id(),
                'company' => session('current_company_id'),
                'ip' => request()->ip(),
            ]);
            throw new HttpResponseException(response()->json([
                'message' => __('This file was rejected by the security scan.'),
                'errors' => ['file' => [__('This file was rejected by the security scan.')]],
            ], 422));
        }
    }

    /**
     * 'stream: OK' → null. 'stream: {sig} FOUND' → the signature. Anything
     * else (ERROR, INSTREAM size limit, truncated/garbage reply) throws —
     * the caller treats it as scanner failure, not as a clean file.
     */
    public static function parseReply(?string $reply): ?string
    {
        $reply = trim((string) $reply);
        if ($reply === 'stream: OK') {
            return null;
        }
        if (preg_match('/^stream: (.+) FOUND$/', $reply, $m)) {
            return $m[1];
        }
        throw new RuntimeException("Unexpected clamd reply: '{$reply}'");
    }

    private function unavailable(string $detail): never
    {
        Log::channel('security')->error('upload scanner unavailable — refusing upload (fail closed): ' . $detail);
        throw new HttpResponseException(response()->json([
            'message' => __('File scanning is temporarily unavailable. Please try again later.'),
        ], 503));
    }
}
