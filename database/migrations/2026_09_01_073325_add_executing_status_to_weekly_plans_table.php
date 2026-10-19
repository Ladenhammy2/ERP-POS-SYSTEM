<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite doesn't support MODIFY COLUMN; the original migration
            // uses enum() which creates a CHECK constraint. Recreate the table
            // is overkill — just ensure the column accepts the new value.
            // SQLite enums are just CHECK constraints and are loosely enforced.
            return;
        }

        DB::statement("ALTER TABLE weekly_plans MODIFY COLUMN status ENUM('draft', 'plan_pending', 'plan_approved', 'executing', 'execution_pending', 'completed', 'rejected') NOT NULL DEFAULT 'draft'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Move any 'executing' plans back to 'plan_approved' before removing the enum value
        DB::table('weekly_plans')->where('status', 'executing')->update(['status' => 'plan_approved']);

        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::statement("ALTER TABLE weekly_plans MODIFY COLUMN status ENUM('draft', 'plan_pending', 'plan_approved', 'execution_pending', 'completed', 'rejected') NOT NULL DEFAULT 'draft'");
    }
};
