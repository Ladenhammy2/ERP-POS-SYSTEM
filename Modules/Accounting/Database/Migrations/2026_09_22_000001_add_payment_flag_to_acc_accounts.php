<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('acc_accounts', function (Blueprint $table) {
            if (! Schema::hasColumn('acc_accounts', 'is_payment_account')) {
                $table->boolean('is_payment_account')->default(false)->after('is_active');
                $table->index('is_payment_account');
            }
            if (! Schema::hasColumn('acc_accounts', 'bank_account_number')) {
                $table->string('bank_account_number', 100)->nullable()->after('is_payment_account');
            }
        });
    }

    public function down(): void
    {
        Schema::table('acc_accounts', function (Blueprint $table) {
            if (Schema::hasColumn('acc_accounts', 'is_payment_account')) {
                $table->dropIndex(['is_payment_account']);
                $table->dropColumn('is_payment_account');
            }
            if (Schema::hasColumn('acc_accounts', 'bank_account_number')) {
                $table->dropColumn('bank_account_number');
            }
        });
    }
};
