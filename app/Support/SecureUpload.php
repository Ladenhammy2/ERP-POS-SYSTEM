<?php

namespace App\Support;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * The single pipeline every file upload in the system flows through.
 *
 *   validate → sniff → re-encode → strip metadata → scan → store
 *
 * Presets live in config/uploads.php. Image payloads are decoded and
 * re-encoded through Intervention/GD — which normalizes the format,
 * destroys appended/polyglot payloads, applies EXIF orientation, and
 * drops ALL EXIF/GPS metadata (GD never carries it into re-encoded
 * output). Non-image payloads (pdf, office, video) are MIME-verified
 * and stored as received — never decoded.
 *
 * Rejections throw HttpResponseException with a generic 422 — internal
 * paths and failure detail never reach the client.
 */
final class SecureUpload
{
    /** Request field name for the current rejection's errors envelope. */
    private static string $field = 'file';

    /** Real-content MIME per extension — client-supplied names are spoofable,
     *  finfo() reads actual bytes. Ported from EmployeeDocumentController. */
    private const EXT_MIMES = [
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'],
        'png' => ['image/png'], 'gif' => ['image/gif'], 'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xls' => ['application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'ppt' => ['application/vnd.ms-powerpoint'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'txt' => ['text/plain'],
        'csv' => ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'],
        'mp4' => ['video/mp4'], 'm4v' => ['video/x-m4v', 'video/mp4'],
        'mov' => ['video/quicktime'], 'webm' => ['video/webm'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
    ];

    /** Never acceptable regardless of extension or preset. */
    private const DANGEROUS_MIMES = [
        'text/html', 'application/xhtml+xml', 'image/svg+xml',
        'text/javascript', 'application/javascript', 'application/x-javascript',
        'application/x-httpd-php', 'text/x-php', 'application/x-sh',
        'application/x-msdownload', 'application/x-dosexec', 'application/x-elf',
    ];

    /**
     * Run the full pipeline. $ctx:
     *  - 'mimes'      — override extension allowlist (e.g. DocumentType row)
     *  - 'max_kb'     — override byte cap (e.g. DocumentType row)
     *  - 'media_type' — selects a 'groups' sub-allowlist (media preset)
     *  - 'dir'        — override storage subdirectory on the local disk
     *  - 'field'      — request field name for the 422 errors envelope
     *                   (default 'file') so per-field form errors still work
     */
    public static function handle(UploadedFile $file, string $presetName, array $ctx = []): StoredUpload
    {
        $preset = config("uploads.presets.{$presetName}")
            ?? throw new \InvalidArgumentException("Unknown upload preset '{$presetName}'.");

        if (isset($preset['groups'])) {
            $group = $preset['groups'][$ctx['media_type'] ?? ''] ?? null;
            if (! $group) {
                self::reject('Invalid media type.');
            }
            $preset = array_merge($preset, $group);
        }

        $allowedExt = array_map('strtolower', $ctx['mimes'] ?? $preset['mimes'] ?? []);
        $maxKb = (int) ($ctx['max_kb'] ?? $preset['max_kb'] ?? 10240);
        self::$field = $ctx['field'] ?? 'file';

        // 1 — byte cap, fail fast before reading content
        $size = $file->getSize() ?: 0;
        if ($size <= 0) {
            self::reject('The uploaded file is empty.');
        }
        if ($size > $maxKb * 1024) {
            self::reject(__('File too large. Maximum: :max KB', ['max' => $maxKb]));
        }

        // 2 — extension allowlist
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, $allowedExt, true)) {
            self::reject(__('File type not allowed. Accepted: :ext', ['ext' => implode(', ', $allowedExt)]));
        }

        // 3+4 — real-content MIME: dangerous denylist, then ext↔MIME match
        $mime = strtolower((string) $file->getMimeType());
        if ($mime === '' || in_array($mime, self::DANGEROUS_MIMES, true)) {
            self::reject('This file type is not allowed for security reasons.');
        }
        if (isset(self::EXT_MIMES[$ext]) && ! in_array($mime, self::EXT_MIMES[$ext], true)) {
            self::reject('File content does not match its extension.');
        }

        $isImage = str_starts_with($mime, 'image/');
        $reencode = $preset['reencode'] ?? null;

        // 5 — pixel cap before ANY decode (decompression-bomb guard)
        if ($isImage) {
            self::guardPixels($file->getRealPath(), (int) ($preset['max_px'] ?? 8192));
        }

        // 6 — decode + re-encode (images only): normalizes format, drops
        // EXIF/GPS and any appended payload; decode failure = corrupt file
        $target = match (true) {
            $isImage && $reencode === 'same' => self::formatForMime($mime),
            $isImage && is_string($reencode) => $reencode,
            default => null,
        };

        $bytes = null;
        if ($target !== null) {
            try {
                $image = ImageManager::usingDriver(Driver::class)
                    ->decodePath($file->getRealPath())
                    ->orient();
                $bytes = (string) $image->encodeUsingFormat(
                    self::formatConstant($target),
                    quality: (int) ($preset['quality'] ?? 85),
                );
            } catch (Throwable) {
                self::reject('The uploaded file could not be processed.');
            }
        }

        // 7 — malware hook (NullScanner until Phase 6 wires ClamAV)
        $scanner = config('uploads.scanner');
        if ($scanner) {
            app($scanner)->scan($file->getRealPath());
        }

        // 8 — store under a random name on the private disk; the original
        // name survives only in the DTO
        $outExt = $target === 'jpeg' ? 'jpg' : ($target ?? $ext);
        $name = Str::random(40) . '.' . $outExt;
        $key = trim($ctx['dir'] ?? $preset['dir'] ?? 'uploads', '/') . '/' . $name;

        if ($bytes !== null) {
            $mime = 'image/' . ($target === 'jpg' ? 'jpeg' : $target);
            $size = strlen($bytes);
            Storage::disk('local')->put($key, $bytes);
        } else {
            $file->storeAs(dirname($key), basename($key), 'local');
        }
        $sha = hash_file('sha256', Storage::disk('local')->path($key));

        return new StoredUpload(
            storage_key: $key,
            mime: $mime,
            size: $size,
            sha256: $sha,
            original_name: $file->getClientOriginalName(),
        );
    }

    /** Convenience for image-only endpoints — rejects non-image presets/files. */
    public static function image(UploadedFile $file, string $presetName, array $ctx = []): StoredUpload
    {
        $preset = config("uploads.presets.{$presetName}", []);
        if (empty($preset['reencode'])) {
            throw new \InvalidArgumentException("Preset '{$presetName}' is not an image preset.");
        }

        return self::handle($file, $presetName, $ctx);
    }

    /** Decoded-pixel cap read from the header only — no decode happens yet. */
    private static function guardPixels(string $path, int $maxSide): void
    {
        $info = @getimagesize($path);
        if ($info === false) {
            self::reject('The uploaded file is not a valid image.');
        }
        [$w, $h] = $info;
        if ($w > $maxSide || $h > $maxSide || $w * $h > (int) config('uploads.max_pixels', 40_000_000)) {
            self::reject('Image dimensions are too large.');
        }
    }

    private static function formatForMime(string $mime): string
    {
        return match ($mime) {
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => 'jpeg',
        };
    }

    private static function formatConstant(string $format): Format
    {
        return match ($format) {
            'png' => Format::PNG,
            'gif' => Format::GIF,
            'webp' => Format::WEBP,
            default => Format::JPEG,
        };
    }

    /** Generic 422 in Laravel's errors envelope — the client sees the field
     *  that failed but no internal detail, path, or reason specifics. */
    private static function reject(string $message): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'errors' => [self::$field => [$message]],
        ], 422));
    }
}
