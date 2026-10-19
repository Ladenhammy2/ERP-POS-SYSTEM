<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->enum('payment_status', ['UNPAID', 'PARTIALLY_PAID', 'PAID'])->default('UNPAID')->after('status');
            $table->decimal('total_paid', 16, 4)->default(0)->after('grand_total');
            $table->decimal('balance_due', 16, 4)->default(0)->after('total_paid');
        });

        Schema::create('purchase_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('payment_no')->unique();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('goods_received_note_id')->nullable()->constrained('goods_received_notes')->nullOnDelete();
            $table->date('payment_date');
            $table->decimal('amount', 16, 4);
            $table->enum('payment_method', ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED'])->default('CASH');
            $table->string('reference_no')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('purchase_order_id');
            $table->index('goods_received_note_id');
            $table->index('payment_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_payments');

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn(['payment_status', 'total_paid', 'balance_due']);
        });
    }
};
