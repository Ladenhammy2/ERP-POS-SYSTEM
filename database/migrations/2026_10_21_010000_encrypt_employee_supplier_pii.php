<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Encrypt HR/supplier PII at rest — national_id, bank_account and
 * tax_id move behind the model's `encrypted` cast. A database dump or
 * backup-file leak no longer yields identity/bank data in cleartext.
 *
 * Columns widen to TEXT first: APP_KEY AES ciphertext is ~60% larger
 * plus IV+MAC, which can overflow a varchar for near-max inputs.
 *
 * The re-encrypt pass is idempotent — values that already decrypt
 * (re-run, or a save that beat the migration) are skipped. Runs in
 * chunks and never aborts the migration on a single bad row.
 */
return new class extends Migration
{
    /** table => [encrypted columns] */
    private const TARGETS = [
        'employees' => ['national_id', 'bank_account', 'tax_id'],
        'suppliers' => ['bank_account'],
    ];

    public function up(): void
    {
        foreach (self::TARGETS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $present = array_values(array_filter(
                $columns,
                fn ($col) => Schema::hasColumn($table, $col)
            ));
            if (! $present) {
                continue;
            }

            Schema::table($table, function (Blueprint $t) use ($present) {
                foreach ($present as $col) {
                    $t->text($col)->nullable()->change();
                }
            });

            DB::table($table)->where(function ($q) use ($present) {
                foreach ($present as $col) {
                    $q->orWhereNotNull($col);
                }
            })->orderBy('id')->chunkById(200, function ($rows) use ($table, $present) {
                foreach ($rows as $row) {
                    $updates = [];
                    foreach ($present as $col) {
                        $raw = $row->{$col};
                        if ($raw === null || $raw === '') {
                            continue;
                        }
                        try {
                            Crypt::decryptString($raw);
                            continue; // already ciphertext
                        } catch (\Throwable) {
                            // plaintext — encrypt below
                        }
                        $updates[$col] = Crypt::encryptString($raw);
                    }
                    if ($updates) {
                        DB::table($table)->where('id', $row->id)->update($updates);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        // Intentionally a no-op: decrypting ciphertext back into
        // plaintext columns would re-expose the data this migration
        // protects, and TEXT columns safely hold plaintext too.
    }
};
