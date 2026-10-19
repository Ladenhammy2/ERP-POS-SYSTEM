<?php

namespace Modules\Repair\Support;

/**
 * Serial/IMEI canonicalization. "123-456", " 123 456 " and "123456" are
 * the same device — flags and duplicate checks compare the normalized
 * form, and `serial_imei_hash` lets checks keep working after the
 * cleartext serial is anonymized for retention.
 */
class RepairSerial
{
    public static function normalize(?string $serial): ?string
    {
        $serial = mb_strtoupper(trim((string) $serial));
        $serial = preg_replace('/[\s\-_]+/', '', $serial);

        return $serial === '' ? null : $serial;
    }

    public static function hash(?string $serial): ?string
    {
        $normalized = self::normalize($serial);

        return $normalized === null ? null : hash('sha256', $normalized);
    }
}
