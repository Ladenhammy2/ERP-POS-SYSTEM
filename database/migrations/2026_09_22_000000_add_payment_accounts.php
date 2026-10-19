<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // payment_account_id references the Accounting module's acc_accounts
        // table — intentionally an unconstrained column so the core schema
        // installs and runs without the module present.
        foreach (['sale_payments', 'purchase_payments', 'expense_payments', 'payslips', 'sales_returns'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->unsignedBigInteger('payment_account_id')->nullable()->after('id')->index();
            });
        }
    }

    public function down(): void
    {
        foreach (['sale_payments', 'purchase_payments', 'expense_payments', 'payslips', 'sales_returns'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropIndex(['payment_account_id']);
                $table->dropColumn('payment_account_id');
            });
        }
    }
};
