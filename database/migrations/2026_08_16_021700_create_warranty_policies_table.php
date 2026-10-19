<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warranty_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->enum('type', ['manufacturer', 'store', 'extended'])->default('store');
            $table->integer('duration_value')->default(12);
            $table->enum('duration_unit', ['days', 'months', 'years'])->default('months');
            $table->json('coverage_scope')->nullable();
            $table->text('terms')->nullable();
            $table->enum('pricing_type', ['none', 'fixed', 'percentage'])->default('none');
            $table->decimal('pricing_value', 10, 2)->nullable();
            $table->boolean('requires_serial')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->index('sort_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warranty_policies');
    }
};
