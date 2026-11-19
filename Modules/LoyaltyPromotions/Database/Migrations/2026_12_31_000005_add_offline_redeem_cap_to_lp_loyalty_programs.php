<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lp_loyalty_programs') && ! Schema::hasColumn('lp_loyalty_programs', 'offline_max_points')) {
            Schema::table('lp_loyalty_programs', function (Blueprint $table) {
                // Max points a terminal may redeem per sale while offline —
                // online redemption stays bounded by balance/order caps.
                // NULL = no extra offline cap.
                $table->integer('offline_max_points')->nullable()->after('max_discount_percentage');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('lp_loyalty_programs') && Schema::hasColumn('lp_loyalty_programs', 'offline_max_points')) {
            Schema::table('lp_loyalty_programs', function (Blueprint $table) {
                $table->dropColumn('offline_max_points');
            });
        }
    }
};
