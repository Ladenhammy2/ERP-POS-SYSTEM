<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * deliveries.status and delivery_trackings.status were free strings —
     * every write came from application code with no database guard, so a
     * typo'd value would silently corrupt the workflow. Constrain both to
     * the eight lifecycle states the code actually writes, matching the
     * enum convention used by weekly_plans/leaves/payslips.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite has no ENUM type — the string columns already behave
            // correctly there.
            return;
        }

        DB::statement("ALTER TABLE deliveries MODIFY COLUMN status ENUM('draft','pending_approval','approved','rejected','out_for_delivery','delivered','completed','cancelled') NOT NULL DEFAULT 'draft'");
        DB::statement("ALTER TABLE delivery_trackings MODIFY COLUMN status ENUM('draft','pending_approval','approved','rejected','out_for_delivery','delivered','completed','cancelled') NOT NULL");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::statement("ALTER TABLE deliveries MODIFY COLUMN status VARCHAR(255) NOT NULL DEFAULT 'draft'");
        DB::statement("ALTER TABLE delivery_trackings MODIFY COLUMN status VARCHAR(255) NOT NULL");
    }
};
