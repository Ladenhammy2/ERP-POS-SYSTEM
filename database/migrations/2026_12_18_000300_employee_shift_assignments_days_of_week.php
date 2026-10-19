<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_shift_assignments', function (Blueprint $table) {
            $table->json('days_of_week')->nullable()->after('effective_to');
        });

        // One row can now cover several weekdays (Mon/Wed/Fri instead of
        // three assignments). Legacy single values become one-element
        // arrays; NULL keeps its "applies every day" meaning.
        DB::table('employee_shift_assignments')
            ->whereNotNull('day_of_week')
            ->update(['days_of_week' => DB::raw('json_array(day_of_week)')]);

        Schema::table('employee_shift_assignments', function (Blueprint $table) {
            $table->dropColumn('day_of_week');
        });
    }

    public function down(): void
    {
        Schema::table('employee_shift_assignments', function (Blueprint $table) {
            $table->unsignedTinyInteger('day_of_week')->nullable()->after('effective_to');
        });

        // Multi-day rows are unrecoverable back to a single int — keep the
        // first listed day so the row still binds to something sensible.
        DB::table('employee_shift_assignments')
            ->whereNotNull('days_of_week')
            ->update(['day_of_week' => DB::raw('cast(json_extract(days_of_week, "$[0]") as unsigned)')]);

        Schema::table('employee_shift_assignments', function (Blueprint $table) {
            $table->dropColumn('days_of_week');
        });
    }
};
