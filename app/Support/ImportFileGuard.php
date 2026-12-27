<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * Pre-parse safety net for spreadsheet imports. Import uploads bypass
 * SecureUpload by design (parse-and-discard), so the container needs its
 * own bomb screen BEFORE PhpSpreadsheet decompresses the payload into
 * memory — an .xlsx is a zip, and a few MB of compressed XML can expand
 * to gigabytes. Entry-count, uncompressed-size, and compression-ratio
 * caps run inside the zip; a row cap runs after parsing to bound both
 * memory and per-import DB work.
 *
 * Throws RuntimeException — the import controllers already map failures
 * to a generic 422, so no new error plumbing is needed.
 */
final class ImportFileGuard
{
    /** Uncompressed payload ceiling inside an .xlsx container. */
    private const MAX_UNCOMPRESSED_BYTES = 128 * 1024 * 1024;

    /** Part ceiling — real workbooks carry a few dozen XML parts. */
    private const MAX_ENTRIES = 500;

    /** Compression-ratio ceiling — XML legitimately reaches ~15:1. */
    private const MAX_RATIO = 150;

    /** Parsed-row ceiling — bounds memory and per-import DB work. */
    public const MAX_ROWS = 10_000;

    /**
     * Screen the uploaded file. Non-zip payloads (csv/txt, binary .xls)
     * cannot expand past their own bytes, so the FormRequest 10MB cap
     * already bounds them — only zip containers get inspected.
     */
    public static function assertSafe(UploadedFile $file): void
    {
        $head = @file_get_contents($file->getRealPath(), false, null, 0, 4);
        if (! is_string($head) || ! str_starts_with($head, "PK\x03\x04")) {
            return;
        }

        $zip = new ZipArchive();
        if (@$zip->open($file->getRealPath(), ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('The uploaded file could not be read.');
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new \RuntimeException('The uploaded file is too large to import.');
            }

            $uncompressed = 0;
            $compressed = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $uncompressed += (int) ($stat['size'] ?? 0);
                $compressed += (int) ($stat['comp_size'] ?? 0);
                if ($uncompressed > self::MAX_UNCOMPRESSED_BYTES) {
                    throw new \RuntimeException('The uploaded file is too large to import.');
                }
            }

            if ($compressed > 0 && intdiv($uncompressed, $compressed) > self::MAX_RATIO) {
                throw new \RuntimeException('The uploaded file is too large to import.');
            }
        } finally {
            $zip->close();
        }
    }

    /** Post-parse row cap — bounds memory AND per-import DB work. */
    public static function assertRowLimit(int $rows): void
    {
        if ($rows > self::MAX_ROWS) {
            throw new \RuntimeException('Too many rows to import at once (maximum ' . self::MAX_ROWS . ').');
        }
    }
}
