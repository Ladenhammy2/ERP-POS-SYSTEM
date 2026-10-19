<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->foreign('shift_instance_id', 'att_events_shift_instance_fk')
                ->references('id')->on('shift_instances')->nullOnDelete();
        });

        Schema::table('attendance_daily', function (Blueprint $table) {
            $table->foreign('shift_instance_id', 'att_daily_shift_instance_fk')
                ->references('id')->on('shift_instances')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->dropForeign('att_events_shift_instance_fk');
        });

        Schema::table('attendance_daily', function (Blueprint $table) {
            $table->dropForeign('att_daily_shift_instance_fk');
        });
    }
};
