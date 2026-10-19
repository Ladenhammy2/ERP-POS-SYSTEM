<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Punch-time exceptions (duplicate punch, geo violation, impossible
        // travel) are raised before the daily row exists, so the FK must be
        // nullable. Enum widened for the two new ingest-time types.
        Schema::table('attendance_exceptions', function (Blueprint $table) {
            $table->unsignedBigInteger('attendance_daily_id')->nullable()->change();
            $table->enum('exception_type', [
                'MISSING_PUNCH', 'MISSING_CLOCK_IN', 'MISSING_CLOCK_OUT',
                'DUPLICATE_PUNCH', 'EARLY_LEAVE', 'LATE_ARRIVAL', 'LONG_BREAK',
                'OUTSIDE_SCHEDULE', 'GEO_VIOLATION', 'RAPID_LOCATION_CHANGE',
            ])->change();
        });

        // STATUS_OVERRIDE corrections carry the status the approver wants the
        // daily row to read; the calculation engine applies the latest
        // approved value on every recalculation.
        Schema::table('attendance_corrections', function (Blueprint $table) {
            $table->enum('requested_status', [
                'PRESENT', 'ABSENT', 'LATE', 'ON_LEAVE', 'HOLIDAY',
                'INCOMPLETE', 'MISSED_PUNCH',
            ])->nullable()->after('requested_time');
        });

        Schema::table('attendance_offline_queue', function (Blueprint $table) {
            $table->boolean('signature_verified')->default(false)->after('client_signature');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_offline_queue', function (Blueprint $table) {
            $table->dropColumn('signature_verified');
        });

        Schema::table('attendance_corrections', function (Blueprint $table) {
            $table->dropColumn('requested_status');
        });

        Schema::table('attendance_exceptions', function (Blueprint $table) {
            $table->enum('exception_type', [
                'MISSING_PUNCH', 'MISSING_CLOCK_IN', 'MISSING_CLOCK_OUT',
                'DUPLICATE_PUNCH', 'EARLY_LEAVE', 'LATE_ARRIVAL', 'LONG_BREAK',
                'OUTSIDE_SCHEDULE',
            ])->change();
            $table->unsignedBigInteger('attendance_daily_id')->nullable(false)->change();
        });
    }
};
