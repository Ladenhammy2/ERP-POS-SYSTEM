<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_registers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('register_no')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('status', ['OPEN', 'CLOSED'])->default('OPEN');
            $table->timestamp('opened_at')->useCurrent();
            $table->timestamp('closed_at')->nullable();
            $table->decimal('opening_float', 16, 4)->default(0);
            $table->decimal('closing_cash_count', 16, 4)->nullable();
            $table->decimal('expected_cash', 16, 4)->nullable();
            $table->decimal('variance', 16, 4)->nullable();
            $table->decimal('total_sales', 16, 4)->default(0);
            $table->decimal('total_cash_sales', 16, 4)->default(0);
            $table->decimal('total_refunds', 16, 4)->default(0);
            $table->decimal('total_payouts', 16, 4)->default(0);
            $table->decimal('total_payins', 16, 4)->default(0);
            $table->text('opening_notes')->nullable();
            $table->text('closing_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->index('user_id');
            $table->index('status');
        });

        Schema::create('pos_register_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('register_id')->constrained('pos_registers')->cascadeOnDelete();
            $table->enum('type', ['PAYIN', 'PAYOUT']);
            $table->decimal('amount', 16, 4);
            $table->string('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('register_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_register_movements');
        Schema::dropIfExists('pos_registers');
    }
};
