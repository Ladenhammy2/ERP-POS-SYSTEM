<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Drop the driver/courier and scheduling columns from the deliveries table.
     * Approval no longer requires assigning a driver or scheduling — the
     * delivery is approved directly and driver assignment happens at dispatch.
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            if (Schema::hasColumn('deliveries', 'driver_name')) {
                $table->dropColumn('driver_name');
            }
            if (Schema::hasColumn('deliveries', 'driver_phone')) {
                $table->dropColumn('driver_phone');
            }
            if (Schema::hasColumn('deliveries', 'tracking_number')) {
                $table->dropColumn('tracking_number');
            }
            if (Schema::hasColumn('deliveries', 'scheduled_date')) {
                $table->dropColumn('scheduled_date');
            }
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->string('driver_name')->nullable()->after('cancellation_reason');
            $table->string('driver_phone')->nullable()->after('driver_name');
            $table->string('tracking_number')->nullable()->after('driver_phone');
            $table->date('scheduled_date')->nullable()->after('requested_date');
        });
    }
};
