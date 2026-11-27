<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_account_id_2')->nullable()->after('payment_account_id')->index();
            $table->decimal('fx_rate', 20, 8)->nullable()->after('payment_account_id_2');
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->dropIndex(['payment_account_id_2']);
            $table->dropColumn(['payment_account_id_2', 'fx_rate']);
        });
    }
};
