<?php

namespace Modules\Notifications\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * App-key-encrypted JSON — gateway credentials (SMTP passwords, SMS API
 * keys, WhatsApp tokens) must not sit as readable JSON in the database
 * or in backups.
 *
 * Reads tolerate legacy plaintext rows: an undecryptable value is
 * decoded as raw JSON instead of throwing, so rows written before this
 * cast existed keep working until the migration re-encrypts them (or a
 * routine save re-writes them encrypted).
 */
class EncryptedJson implements CastsAttributes
{
    public function get($model, string $key, $value, array $attributes): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($value), true);
        } catch (DecryptException) {
            $decoded = json_decode($value, true); // legacy plaintext row
        }

        return is_array($decoded) ? $decoded : null;
    }

    public function set($model, string $key, $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return Crypt::encryptString(json_encode($value));
    }
}
