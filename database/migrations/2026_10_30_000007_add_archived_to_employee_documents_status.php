<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite has no ENUM type — the string column already accepts
            // 'archived'.
            return;
        }

        DB::statement("ALTER TABLE employee_documents MODIFY COLUMN status ENUM('pending_review','approved','rejected','changes_requested','expired','superseded','withdrawn','archived') NOT NULL DEFAULT 'pending_review'");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::statement("ALTER TABLE employee_documents MODIFY COLUMN status ENUM('pending_review','approved','rejected','changes_requested','expired','superseded','withdrawn') NOT NULL DEFAULT 'pending_review'");
    }
};
