<?php

/*
|--------------------------------------------------------------------------
| Secure upload presets — config/uploads.php
|--------------------------------------------------------------------------
|
| Every file upload in the system flows through App\Support\SecureUpload
| with one of these presets. A preset declares the extension allowlist,
| byte cap, pixel cap, whether the payload is re-encoded (images only —
| re-encoding normalizes type, destroys polyglot payloads, and strips
| EXIF/GPS metadata), and the storage directory.
|
| reencode values:
|   'webp'|'jpeg'|'png'|'gif' — image inputs are re-encoded to this format
|   'same'                   — image inputs re-encoded to their own format
|   null                     — pass through untouched (non-image payloads)
|
| Non-image payloads (pdf, office docs, video, zip) are never re-encoded;
| they are MIME-verified and stored as received.
|
*/

return [

    // Hard cap on decoded pixel count — decompression-bomb guard applied
    // BEFORE any decode attempt.
    'max_pixels' => 40_000_000,

    // Malware scanner hook: FQCN of a class with `scan(string $path): void`
    // that throws on a positive hit. The bundled ClamAV client is
    // App\Support\UploadScanners\ClamAvScanner (clamd INSTREAM over TCP);
    // a scanner outage fails CLOSED. Null = scanning skipped.
    'scanner' => env('UPLOAD_SCANNER'),

    // The universe of extensions a DocumentType row may allow. Every entry
    // is verified by SecureUpload's ext↔mime map (EXT_MIMES), so an admin
    // widening a type can never extend the upload surface past what can be
    // content-verified. SecureUpload also hard-rejects unmapped extensions
    // at store time — this list is the UX-side clamp, that is the choke.
    'document_extensions' => [
        'pdf', 'jpg', 'jpeg', 'png', 'webp',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv',
    ],

    'presets' => [

        // Product photos — shown on POS tiles, receipts, catalog.
        'product' => [
            'mimes' => ['jpg', 'jpeg', 'png', 'webp', 'gif'],
            'max_kb' => 2048,
            'max_px' => 4096,
            'reencode' => 'webp',
            'quality' => 85,
            'dir' => 'product-images',
        ],

        // Company logos + letterheads — invoice/PDF branding. NO svg:
        // inline SVG is a stored-XSS vector, raster formats only.
        'logo' => [
            'mimes' => ['jpg', 'jpeg', 'png', 'webp'],
            'max_kb' => 2048,
            'max_px' => 2048,
            'reencode' => 'webp',
            'quality' => 85,
            'dir' => 'branding',
        ],

        // People photos — employee profile pictures.
        'photo' => [
            'mimes' => ['jpg', 'jpeg', 'png', 'webp'],
            'max_kb' => 2048,
            'max_px' => 4096,
            'reencode' => 'jpeg',
            'quality' => 85,
            'dir' => 'photos',
        ],

        // Generic record attachments — expense receipts, maintenance
        // invoices, proposals. Images still get re-encoded ('same' keeps
        // the format); office/pdf payloads pass through MIME-verified.
        'attachment' => [
            'mimes' => ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'csv'],
            'max_kb' => 10240,
            'max_px' => 8192,
            'reencode' => 'same',
            'quality' => 85,
            'dir' => 'attachments',
        ],

        // Activity media — images, video, documents. The caller passes
        // media_type in ctx; each group keeps its own allowlist.
        'media' => [
            'max_kb' => 51200,
            'max_px' => 8192,
            'dir' => 'activity-media',
            'groups' => [
                'Image' => ['mimes' => ['jpg', 'jpeg', 'png', 'gif', 'webp'], 'reencode' => 'same', 'quality' => 85],
                'Video' => ['mimes' => ['mp4', 'm4v', 'mov', 'webm'], 'reencode' => null],
                'Document' => ['mimes' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv'], 'reencode' => null],
            ],
        ],

        // Payment proofs — subscription screenshots/PDF receipts.
        'proof' => [
            'mimes' => ['jpg', 'jpeg', 'png', 'pdf'],
            'max_kb' => 5120,
            'max_px' => 8192,
            'reencode' => 'same',
            'quality' => 85,
            'dir' => 'payment-proofs',
        ],

        // Employee documents — the allowlist + size come from the
        // DocumentType row at call time (ctx), this preset only supplies
        // the directory and fallback caps.
        'document' => [
            'mimes' => ['pdf', 'jpg', 'jpeg', 'png', 'docx'],
            'max_kb' => 51200,
            'max_px' => 8192,
            'reencode' => 'same',
            'quality' => 85,
            'dir' => 'employee-documents',
        ],

    ],
];
