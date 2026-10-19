<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Maker-checker: manual entries land as 'draft' and only count once a
        // second user approves them into 'posted'.
        Schema::table('acc_journals', function (Blueprint $table) {
            $table->foreignId('approved_by')->nullable()->after('created_by')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
        });

        if (DB::getDriverName() === 'sqlite') {
            // SQLite has no ENUM — the column is a plain string already.
        } else {
            DB::statement("ALTER TABLE acc_journals MODIFY COLUMN status ENUM('draft','posted','voided') NOT NULL DEFAULT 'posted'");
        }

        // Reopening a closed period is a sensitive event — record who, when
        // and why instead of wiping the close evidence.
        Schema::table('acc_periods', function (Blueprint $table) {
            $table->timestamp('reopened_at')->nullable()->after('closed_by');
            $table->foreignId('reopened_by')->nullable()->after('reopened_at')
                ->constrained('users')->nullOnDelete();
            $table->string('reopen_reason', 500)->nullable()->after('reopened_by');
        });
    }

    public function down(): void
    {
        Schema::table('acc_periods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reopened_by');
            $table->dropColumn(['reopened_at', 'reopen_reason']);
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE acc_journals MODIFY COLUMN status ENUM('posted','voided') NOT NULL DEFAULT 'posted'");
        }

        Schema::table('acc_journals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn('approved_at');
        });
    }
};
