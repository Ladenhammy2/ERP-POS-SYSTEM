<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-tenant upload accounting.
 *
 * `storage_files` is the ledger: one row per file SecureUpload stores on
 * the private disk. It exists because upload dirs are tenant-flat
 * (`product-images/{rand}.webp`) — the file's company attribution can't
 * be derived from the path, and "which rows reference this file" spans a
 * dozen tables. Reconcile + Phase-6 orphan gc read this table instead of
 * re-walking every owning model.
 *
 * `company_storage_usage` is the denormalized byte counter the quota
 * check reads on every upload — cheap point reads, drift repaired by
 * `storage:reconcile` from the ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('storage_files')) {
            Schema::create('storage_files', function (Blueprint $table) {
                $table->id();
                // NULL for platform-scope files (e.g. a registration logo
                // stored before its tenant row exists) — assigned on commit.
                $table->foreignId('company_id')->nullable()->index();
                $table->string('disk', 20)->default('local');
                $table->string('path', 500);
                $table->unsignedBigInteger('bytes');
                $table->timestamps();

                $table->unique(['disk', 'path']);
            });
        }

        if (! Schema::hasTable('company_storage_usage')) {
            Schema::create('company_storage_usage', function (Blueprint $table) {
                $table->foreignId('company_id')->primary();
                $table->unsignedBigInteger('used_bytes')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_storage_usage');
        Schema::dropIfExists('storage_files');
    }
};
