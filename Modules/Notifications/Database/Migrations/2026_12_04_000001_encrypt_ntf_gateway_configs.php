<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Re-encrypt gateway credentials at rest. The EncryptedJson cast reads
 * legacy plaintext rows transparently; this migration converts them so a
 * database dump or backup stops carrying live SMS/SMTP/WhatsApp keys.
 */
return new class extends Migration
{
    private const COLUMNS = ['smtp_config', 'sms_config', 'whatsapp_config'];

    public function up(): void
    {
        if (! Schema::hasTable('ntf_settings')) {
            return;
        }

        DB::table('ntf_settings')->orderBy('id')->chunk(50, function ($rows) {
            foreach ($rows as $row) {
                $updates = [];

                foreach (self::COLUMNS as $col) {
                    $raw = $row->{$col};
                    if ($raw === null || $raw === '') {
                        continue;
                    }

                    try {
                        Crypt::decryptString($raw);
                        continue; // already encrypted
                    } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                        $decoded = json_decode($raw, true);
                    }

                    if (is_array($decoded)) {
                        $updates[$col] = Crypt::encryptString(json_encode($decoded));
                    }
                }

                if ($updates) {
                    DB::table('ntf_settings')->where('id', $row->id)->update($updates);
                }
            }
        });
    }

    public function down(): void
    {
        // Reversible only with the app key — intentionally not automated.
    }
};
