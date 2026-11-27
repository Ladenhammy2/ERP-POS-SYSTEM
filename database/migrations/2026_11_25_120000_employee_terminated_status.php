<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds the 'terminated' employment status plus its audit trail —
     * termination_date / termination_reason are only meaningful while the
     * status is 'terminated' (the controller nulls them on reactivation).
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->enum('status', ['active', 'inactive', 'terminated'])
                ->default('active')
                ->change();
            $table->date('termination_date')->nullable()->after('status');
            $table->string('termination_reason', 500)->nullable()->after('termination_date');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['termination_date', 'termination_reason']);
        });
        DB::table('employees')->where('status', 'terminated')->update(['status' => 'inactive']);
        Schema::table('employees', function (Blueprint $table) {
            $table->enum('status', ['active', 'inactive'])->default('active')->change();
        });
    }
};
