<?php

namespace App\Support;

use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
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

    /** File + preset of the in-flight handle() — rejection telemetry reads
     *  them so every security-log line carries what was refused. */
    private static ?UploadedFile $activeFile = null;
    private static ?string $activePreset = null;

    /**
     * Files stored inside an open transaction, tagged with the nesting
     * level at store-time — a rollback deletes the files the aborted
     * write would have orphaned (the afterCommit inverse). Cleared on
     * outermost commit; level-0 entries belong to the caller's own
     * catch-cleanup, never to someone else's rollback.
     */
    private static array $pending = [];

    /** Dispatchers the tx listeners are bound to — keyed by instance id
     *  because tests boot a fresh `events` dispatcher per case while the
     *  statics persist process-wide. */
    private static array $listenersBound = [];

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

    /** OOXML extensions — ZIP containers whose parts are inspected. */
    private const OOXML_EXTS = ['docx', 'xlsx', 'pptx'];

    /** Legacy compound-file extensions scanned for VBA project markers. */
    private const CFB_EXTS = ['doc', 'xls', 'ppt'];

    /**
     * OOXML part names that only exist to carry active, embedded, or
     * remotely-resolved content — macros, OLE objects, ActiveX, external
     * workbook links, query/connection definitions, and web extensions
     * (taskpane add-ins load remote HTML/JS). A document containing any
     * of them is never safe to keep.
     */
    private const OOXML_DENY_PATTERN = '#vbaProject|oleObject|activeX|embeddings/|externalLink|queryTable|connections\.xml|webExtension#i';

    /**
     * PDF name keys carrying active content — JavaScript, file-launch
     * actions, embedded payloads, Flash/RichMedia, XFA scriptable forms,
     * remote form submission, and file-collection portfolios. The
     * lookahead uses the PDF delimiter set so the keys must sit at a
     * real name boundary — literal text mentioning them can't match.
     */
    private const PDF_DANGER_PATTERN = '#/(?:JavaScript|JS|Launch|EmbeddedFiles?|RichMedia|XFA|SubmitForm|Collection)(?=[\x00-\x20\x28\x29\x3C\x3E\x5B\x5D\x7B\x7D\x2F\x25]|$)#';

    /**
     * CFB directory names marking a VBA project inside a legacy
     * .doc/.xls/.ppt — the project root entry is always present when
     * macros exist. Matched as ASCII and UTF-16LE (the encoding CFB
     * directory entries actually use).
     */
    private const CFB_VBA_MARKERS = ['_VBA_PROJECT_CUR', '_VBA_PROJECT'];

    /**
     * Run the full pipeline. $ctx:
     *  - 'mimes'      — override extension allowlist (e.g. DocumentType row)
     *  - 'max_kb'     — override byte cap (e.g. DocumentType row)
     *  - 'media_type' — selects a 'groups' sub-allowlist (media preset)
     *  - 'dir'        — override storage subdirectory on the local disk
     *  - 'field'      — request field name for the 422 errors envelope
     *                   (default 'file') so per-field form errors still work
     *  - 'company_id' — tenant the file counts against (storage quota +
     *                   ledger); defaults to the session company. NULL is
     *                   platform-scope — registration binds it later via
     *                   StorageUsage::assignCompany().
     */
    public static function handle(UploadedFile $file, string $presetName, array $ctx = []): StoredUpload
    {
        $preset = config("uploads.presets.{$presetName}")
            ?? throw new \InvalidArgumentException("Unknown upload preset '{$presetName}'.");

        self::$activePreset = $presetName;
        self::$activeFile = $file;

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

        $companyId = isset($ctx['company_id'])
            ? ((int) $ctx['company_id'] ?: null)
            : ((int) session('current_company_id') ?: null);

        // Package storage cap — checked on the INCOMING size before any
        // decode work; the ledger credits the smaller stored size later.
        StorageUsage::assertWithinLimit($companyId, $size);

        // 2 — extension allowlist
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, $allowedExt, true)) {
            self::reject(__('File type not allowed. Accepted: :ext', ['ext' => implode(', ', $allowedExt)]));
        }
        // An extension with no real-content MIME map can't be verified —
        // ctx overrides may widen a preset's allowlist, never past the
        // verifiable universe (e.g. a DocumentType row is clamped here).
        if (! isset(self::EXT_MIMES[$ext])) {
            self::reject('File type not allowed.');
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

        // 5b — pass-through payloads can't be normalized by re-encoding,
        // so their containers are inspected for weaponized parts instead:
        // OOXML macros/OLE/ActiveX/external rels, PDF action keys, and
        // legacy-CFB VBA markers.
        if (! $isImage) {
            self::inspectPayload($file->getRealPath(), $ext);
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

        // Ledger + quota counter — inside the caller's transaction when
        // one is open, committed immediately otherwise. The pending
        // tracker deletes the file if that transaction rolls back.
        StorageUsage::creditStored($companyId, 'local', $key, $size);
        self::trackRollback($key);

        $sha = hash_file('sha256', Storage::disk('local')->path($key));

        return new StoredUpload(
            storage_key: $key,
            mime: $mime,
            size: $size,
            sha256: $sha,
            original_name: $file->getClientOriginalName(),
        );
    }

    /**
     * Remember a stored file until the surrounding transaction commits —
     * a rollback unlinks it. The ledger write shares the transaction's
     * fate (SQL rolls back with it); the FILE can't, so this is the
     * file-side half of atomicity. Listeners bind lazily on first store.
     */
    private static function trackRollback(string $key): void
    {
        $connection = DB::connection();
        $level = $connection->transactionLevel();

        if ($level === 0) {
            return; // no transaction — nothing can roll the file back
        }

        self::$pending[$connection->getName()][] = ['level' => $level, 'key' => $key];

        $dispatcherId = spl_object_id(Event::getFacadeRoot());
        if (isset(self::$listenersBound[$dispatcherId])) {
            return;
        }
        self::$listenersBound[$dispatcherId] = true;

        // A rollback frees files registered deeper than the level it
        // leaves behind — covers nested savepoints correctly.
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) {
            $name = $event->connection->getName();
            $post = $event->connection->transactionLevel();

            $keep = [];
            foreach (self::$pending[$name] ?? [] as $entry) {
                if ($entry['level'] > $post) {
                    Storage::disk('local')->delete($entry['key']);
                } else {
                    $keep[] = $entry;
                }
            }
            self::$pending[$name] = $keep;
        });

        // Outermost commit releases the connection's tracked files.
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) {
            if ($event->connection->transactionLevel() === 0) {
                self::$pending[$event->connection->getName()] = [];
            }
        });
    }

    /**
     * Container inspection for payloads stored as-received — the only
     * chance to catch weaponized content that re-encoding would have
     * destroyed. OOXML parts are enumerated by name (+ .rels targets);
     * PDFs and legacy CFB binaries are scanned for action/VBA markers.
     * A compressed object stream can still hide a key from the byte
     * scan — this is a heuristic layer, not a PDF parser; the scanner
     * hook (uploads.scanner) is the belt.
     */
    private static function inspectPayload(string $path, string $ext): void
    {
        match (true) {
            in_array($ext, self::OOXML_EXTS, true) => self::inspectOpenXml($path),
            $ext === 'pdf' => self::inspectPdf($path),
            in_array($ext, self::CFB_EXTS, true) => self::inspectCfb($path),
            default => null,
        };
    }

    private static function inspectOpenXml(string $path): void
    {
        $zip = new \ZipArchive();
        // finfo already resolved the OOXML mime, which requires the zip
        // structure — a failure here means the container is corrupt.
        // (Encrypted OOXML is a CFB file: it never resolves the OOXML
        // mime and dies at the MIME gate before this point.)
        if (@$zip->open($path, \ZipArchive::RDONLY) !== true) {
            self::reject('The uploaded file could not be processed.');
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match(self::OOXML_DENY_PATTERN, $name) === 1) {
                    self::reject('This document contains content that is not allowed.');
                }
                // .rels parts may resolve to remote targets — template
                // injection, UNC credential-leak, external DDE links.
                if (str_ends_with($name, '.rels')) {
                    $rels = $zip->getFromIndex($i);
                    if ($rels !== false
                        && preg_match('#TargetMode\s*=\s*["\']External["\']#i', $rels) === 1) {
                        self::reject('This document contains content that is not allowed.');
                    }
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function inspectPdf(string $path): void
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            self::reject('The uploaded file could not be processed.');
        }
        if (preg_match(self::PDF_DANGER_PATTERN, $bytes) === 1) {
            self::reject('This document contains content that is not allowed.');
        }
    }

    private static function inspectCfb(string $path): void
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            self::reject('The uploaded file could not be processed.');
        }
        foreach (self::CFB_VBA_MARKERS as $marker) {
            if (str_contains($bytes, $marker)
                || str_contains($bytes, mb_convert_encoding($marker, 'UTF-16LE', 'ASCII'))) {
                self::reject('This document contains content that is not allowed.');
            }
        }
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
     *  that failed but no internal detail, path, or reason specifics. The
     *  detail goes to the security channel instead: reason, what was sent
     *  (name/ext/sniffed mime/size/hash), and who sent it — rejection
     *  spikes are the early-warning signal for someone probing the
     *  upload surface. */
    private static function reject(string $message): never
    {
        $file = self::$activeFile;
        Log::channel('security')->warning('upload rejected', [
            'reason' => $message,
            'preset' => self::$activePreset,
            'field' => self::$field,
            'file' => $file?->getClientOriginalName(),
            'ext' => $file ? strtolower($file->getClientOriginalExtension()) : null,
            'mime' => $file ? strtolower((string) $file->getMimeType()) : null,
            'size' => $file?->getSize(),
            'sha256' => $file
                ? (@hash_file('sha256', (string) $file->getRealPath()) ?: null)
                : null,
            'user' => auth()->id(),
            'company' => session('current_company_id'),
            'ip' => request()->ip(),
        ]);

        throw new HttpResponseException(response()->json([
            'message' => $message,
            'errors' => [self::$field => [$message]],
        ], 422));
    }
}
