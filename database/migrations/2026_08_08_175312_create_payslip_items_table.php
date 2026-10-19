<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payslip_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payslip_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['allowance', 'deduction']);
            $table->string('name');
            $table->decimal('amount', 12, 2)->default(0);
            $table->boolean('is_percentage')->default(false);
            $table->string('calculation_base')->nullable();
            $table->timestamps();

            $table->index('payslip_id');
            $table->index('type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payslip_items');
    }
};
