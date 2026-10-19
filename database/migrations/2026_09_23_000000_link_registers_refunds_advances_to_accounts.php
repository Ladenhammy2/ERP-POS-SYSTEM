<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // payment_account_id / contra_account_id reference the Accounting
        // module's acc_accounts table — intentionally unconstrained columns
        // so the core schema installs and runs without the module present.
        Schema::table('pos_registers', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_account_id')->nullable()->after('branch_id')->index();
        });

        Schema::table('pos_register_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_account_id')->nullable()->after('register_id')->index();
            $table->unsignedBigInteger('contra_account_id')->nullable()->after('payment_account_id')->index();
        });

        Schema::table('sale_refunds', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_account_id')->nullable()->after('id')->index();
            $table->foreignId('register_id')->nullable()->after('sales_return_id')->constrained('pos_registers')->nullOnDelete();
        });

        Schema::table('advance_salary_requests', function (Blueprint $table) {
            $table->string('payment_method', 50)->nullable()->after('status');
            $table->unsignedBigInteger('payment_account_id')->nullable()->after('payment_method')->index();
        });
    }

    public function down(): void
    {
        Schema::table('advance_salary_requests', function (Blueprint $table) {
            $table->dropIndex(['payment_account_id']);
            $table->dropColumn(['payment_account_id', 'payment_method']);
        });

        Schema::table('sale_refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('register_id');
            $table->dropIndex(['payment_account_id']);
            $table->dropColumn('payment_account_id');
        });

        Schema::table('pos_register_movements', function (Blueprint $table) {
            $table->dropIndex(['contra_account_id']);
            $table->dropIndex(['payment_account_id']);
            $table->dropColumn(['contra_account_id', 'payment_account_id']);
        });

        Schema::table('pos_registers', function (Blueprint $table) {
            $table->dropIndex(['payment_account_id']);
            $table->dropColumn('payment_account_id');
        });
    }
};
