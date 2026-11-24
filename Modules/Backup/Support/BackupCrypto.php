<?php

namespace Modules\Backup\Support;

/**
 * Streaming AES-256-CTR + HMAC-SHA256 file encryption for backup artifacts.
 *
 * sodium isn't enabled on this stack, so this rolls chunked OpenSSL instead of
 * secretstream — the format is deliberately simple so a restore never needs
 * this codebase, only the key:
 *
 *   MAGIC "BKPENC01"
 *   chunk*  = [4-byte BE ciphertext length][16-byte IV][ciphertext]  (≤1 MB plain each)
 *   trailer = "BKPMAC01" [32-byte HMAC-SHA256 over MAGIC + all frames]
 *
 * Encrypt-then-MAC; keys derive from a single 64-hex BACKUP_ENCRYPTION_KEY.
 */
class BackupCrypto
{
    private const MAGIC = 'BKPENC01';
    private const MAC_MAGIC = 'BKPMAC01';
    private const CHUNK = 1048576; // 1 MB plaintext per frame

    public static function enabled(): bool
    {
        return (bool) config('backup.encryption_key');
    }

    /** @return array{0:string,1:string} [encryption key, mac key] */
    private static function keys(): array
    {
        $hex = (string) config('backup.encryption_key');
        $raw = @hex2bin($hex);
        if ($raw === false || strlen($raw) !== 32) {
            throw new \RuntimeException(__('BACKUP_ENCRYPTION_KEY must be 64 hex chars (32 bytes) — generate with: php -r "echo bin2hex(random_bytes(32));"'));
        }

        return [
            hash('sha256', $raw.'|enc', true),
            hash('sha256', $raw.'|mac', true),
        ];
    }

    /**
     * Encrypt $src → $dst. Caller deletes/keeps $src.
     */
    public static function encryptFile(string $src, string $dst): void
    {
        [$encKey, $macKey] = self::keys();

        $in = fopen($src, 'rb');
        $out = fopen($dst, 'wb');
        if (! $in || ! $out) {
            throw new \RuntimeException(__('Cannot open backup files for encryption.'));
        }

        $mac = hash_init('sha256', HASH_HMAC, $macKey);
        fwrite($out, self::MAGIC);
        hash_update($mac, self::MAGIC);

        while (! feof($in)) {
            $plain = fread($in, self::CHUNK);
            if ($plain === false || $plain === '') {
                break;
            }
            $iv = random_bytes(16);
            $cipher = openssl_encrypt($plain, 'aes-256-ctr', $encKey, OPENSSL_RAW_DATA, $iv);
            if ($cipher === false) {
                fclose($in); fclose($out);
                throw new \RuntimeException(__('openssl_encrypt failed during backup encryption.'));
            }
            $frame = pack('N', strlen($cipher)).$iv.$cipher;
            fwrite($out, $frame);
            hash_update($mac, $frame);
        }

        fwrite($out, self::MAC_MAGIC.hash_final($mac, true));
        fclose($in);
        fclose($out);
    }

    /**
     * Decrypt $src → $dst. Verifies the HMAC trailer first — a tampered or
     * truncated file throws before any plaintext is written.
     */
    public static function decryptFile(string $src, string $dst): void
    {
        self::verifyMac($src);

        [$encKey] = self::keys();
        $in = fopen($src, 'rb');
        $out = fopen($dst, 'wb');
        if (! $in || ! $out) {
            throw new \RuntimeException(__('Cannot open backup files for decryption.'));
        }

        fread($in, strlen(self::MAGIC)); // verified already
        while (true) {
            $head = fread($in, 4);
            if ($head === false || strlen($head) < 4) {
                fclose($in); fclose($out);
                throw new \RuntimeException(__('Truncated encrypted backup.'));
            }
            $len = unpack('N', $head)[1];
            $iv = fread($in, 16);
            $cipher = self::readFully($in, $len);
            if (strlen($iv) !== 16 || strlen($cipher) !== $len) {
                fclose($in); fclose($out);
                throw new \RuntimeException(__('Truncated encrypted backup frame.'));
            }
            $plain = openssl_decrypt($cipher, 'aes-256-ctr', $encKey, OPENSSL_RAW_DATA, $iv);
            if ($plain === false) {
                fclose($in); fclose($out);
                throw new \RuntimeException(__('openssl_decrypt failed — wrong key or corrupt frame.'));
            }
            fwrite($out, $plain);

            $next = fread($in, strlen(self::MAC_MAGIC));
            if ($next === self::MAC_MAGIC) {
                break; // trailer reached — MAC verified in pass 1
            }
            if ($next === false || $next === '') {
                fclose($in); fclose($out);
                throw new \RuntimeException(__('Encrypted backup missing MAC trailer.'));
            }
            // push the 4 length bytes back for the next frame — they ARE the next len
            fseek($in, -strlen(self::MAC_MAGIC), SEEK_CUR);
        }

        fclose($in);
        fclose($out);
    }

    /**
     * Stream-verify the MAC trailer without decrypting.
     */
    private static function verifyMac(string $src): void
    {
        [, $macKey] = self::keys();
        $size = filesize($src);
        if ($size < strlen(self::MAGIC) + 4 + 16 + strlen(self::MAC_MAGIC) + 32) {
            throw new \RuntimeException(__('File too small to be an encrypted backup.'));
        }

        $in = fopen($src, 'rb');
        $mac = hash_init('sha256', HASH_HMAC, $macKey);

        $magic = fread($in, strlen(self::MAGIC));
        if ($magic !== self::MAGIC) {
            fclose($in);
            throw new \RuntimeException(__('Not an encrypted backup (bad magic).'));
        }
        hash_update($mac, $magic);

        // Frames end at filesize - 8 - 32
        $framesEnd = $size - strlen(self::MAC_MAGIC) - 32;
        while (ftell($in) < $framesEnd) {
            $read = min(self::CHUNK + 20, $framesEnd - ftell($in)); // worst-case frame envelope
            $data = fread($in, $read);
            if ($data === false || $data === '') {
                break;
            }
            hash_update($mac, $data);
        }

        $tailMagic = fread($in, strlen(self::MAC_MAGIC));
        $tailMac = fread($in, 32);
        fclose($in);

        if ($tailMagic !== self::MAC_MAGIC || strlen($tailMac) !== 32
            || ! hash_equals(hash_final($mac, true), $tailMac)) {
            throw new \RuntimeException(__('Encrypted backup failed integrity check (HMAC mismatch) — file tampered or truncated.'));
        }
    }

    private static function readFully($in, int $len): string
    {
        $data = '';
        while (strlen($data) < $len && ! feof($in)) {
            $data .= fread($in, $len - strlen($data));
        }

        return $data;
    }
}
