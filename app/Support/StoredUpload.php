<?php

namespace App\Support;

/**
 * Result of a successful SecureUpload pipeline run — everything a caller
 * needs to persist a reference to the stored file.
 */
final class StoredUpload
{
    public function __construct(
        public readonly string $storage_key,
        public readonly string $mime,
        public readonly int $size,
        public readonly string $sha256,
        public readonly string $original_name,
    ) {}
}
