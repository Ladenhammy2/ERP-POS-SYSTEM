<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite enums are loosely-enforced CHECK constraints from the
            // original create migration — the new value is already accepted.
            return;
        }

        DB::statement("ALTER TABLE leave_requests MODIFY COLUMN status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        // Cancelled rows can't fit the old enum — map them to rejected
        // before shrinking it back.
        DB::table('leave_requests')->where('status', 'cancelled')->update(['status' => 'rejected']);

        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::statement("ALTER TABLE leave_requests MODIFY COLUMN status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending'");
    }
};
