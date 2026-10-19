<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cash payouts (supplier payments, expense payments) move physical
        // money out of a drawer — link them to the register so the Z-report
        // expected_cash can count what left the till.
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->foreignId('register_id')->nullable()->after('goods_received_note_id')
                ->constrained('pos_registers')->nullOnDelete();
        });

        Schema::table('expense_payments', function (Blueprint $table) {
            $table->foreignId('register_id')->nullable()->after('expense_id')
                ->constrained('pos_registers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('register_id');
        });

        Schema::table('expense_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('register_id');
        });
    }
};
