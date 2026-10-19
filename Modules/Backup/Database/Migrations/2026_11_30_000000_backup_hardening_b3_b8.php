<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backup hardening B3–B8: integrity hashes, encryption/offsite markers,
 * and a kind column so file-upload archives ride the same run ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->string('kind', 10)->default('db')->after('filename'); // db | files | binlog
            $table->string('sha256', 64)->nullable()->after('size_bytes');
            $table->boolean('encrypted')->default(false)->after('sha256');
            $table->timestamp('uploaded_at')->nullable()->after('encrypted'); // offsite copy succeeded
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->dropColumn(['kind', 'sha256', 'encrypted', 'uploaded_at']);
        });
    }
};
