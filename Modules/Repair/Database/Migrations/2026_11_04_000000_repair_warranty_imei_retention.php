<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R16 warranty fields, R17 IMEI flags + serial hash, R20 retention columns.
 * serial_imei_hash lets duplicate/flag checks keep working after a job's
 * serial is anonymized for retention.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rep_job_sheets')) {
            Schema::table('rep_job_sheets', function (Blueprint $table) {
                if (! Schema::hasColumn('rep_job_sheets', 'warranty_days')) {
                    $table->unsignedSmallInteger('warranty_days')->nullable()->after('expected_delivery_at');
                    $table->date('warranty_until')->nullable()->after('warranty_days');
                    $table->char('serial_imei_hash', 64)->nullable()->index()->after('serial_imei');
                    $table->timestamp('anonymized_at')->nullable()->after('device_password');
                }
            });

            // Backfill hashes for existing serials so anonymization is
            // seamless once retention runs.
            DB::table('rep_job_sheets')->whereNotNull('serial_imei')->whereNull('serial_imei_hash')
                ->orderBy('id')->chunk(200, function ($rows) {
                    foreach ($rows as $row) {
                        DB::table('rep_job_sheets')->where('id', $row->id)->update([
                            'serial_imei_hash' => hash('sha256', mb_strtoupper(trim((string) $row->serial_imei))),
                        ]);
                    }
                });
        }

        if (Schema::hasTable('rep_settings')) {
            Schema::table('rep_settings', function (Blueprint $table) {
                if (! Schema::hasColumn('rep_settings', 'default_warranty_days')) {
                    // 0/NULL = no warranty offered; set e.g. 90 to default on intake.
                    $table->unsignedSmallInteger('default_warranty_days')->nullable()->default(0);
                    // 0 = keep closed job PII forever; otherwise anonymize after N days.
                    $table->unsignedSmallInteger('data_retention_days')->nullable()->default(0);
                }
            });
        }

        if (! Schema::hasTable('rep_imei_flags')) {
            Schema::create('rep_imei_flags', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                // Normalized (trim+upper) serial — a stolen/known-bad device
                // is refused at intake no matter the branch it walks into.
                $table->string('serial_imei', 50);
                $table->string('reason', 500);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'serial_imei']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rep_imei_flags');
        if (Schema::hasTable('rep_job_sheets') && Schema::hasColumn('rep_job_sheets', 'serial_imei_hash')) {
            Schema::table('rep_job_sheets', fn (Blueprint $table) => $table->dropColumn([
                'warranty_days', 'warranty_until', 'serial_imei_hash', 'anonymized_at',
            ]));
        }
        if (Schema::hasTable('rep_settings') && Schema::hasColumn('rep_settings', 'default_warranty_days')) {
            Schema::table('rep_settings', fn (Blueprint $table) => $table->dropColumn(['default_warranty_days', 'data_retention_days']));
        }
    }
};
