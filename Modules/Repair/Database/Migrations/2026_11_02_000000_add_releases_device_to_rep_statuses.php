<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Statuses that hand the device back to the customer (e.g. "Delivered").
 * Moving a job into one requires a fully paid invoice unless the actor
 * holds repair.release_unpaid — the device is the only leverage left.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rep_statuses') || Schema::hasColumn('rep_statuses', 'releases_device')) {
            return;
        }

        Schema::table('rep_statuses', function (Blueprint $table) {
            $table->boolean('releases_device')->default(false)->after('is_terminal');
        });

        // Seeded workflow: "Delivered" is the hand-over status.
        DB::table('rep_statuses')->where('name', 'Delivered')->update(['releases_device' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('rep_statuses', 'releases_device')) {
            Schema::table('rep_statuses', function (Blueprint $table) {
                $table->dropColumn('releases_device');
            });
        }
    }
};
