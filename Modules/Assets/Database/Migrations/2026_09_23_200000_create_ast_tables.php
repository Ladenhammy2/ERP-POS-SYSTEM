<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ast_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'name']);
        });

        Schema::create('ast_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('asset_code');
            $table->string('name');
            $table->foreignId('category_id')->constrained('ast_categories')->cascadeOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->date('purchase_date')->nullable();
            $table->decimal('purchase_price', 22, 4)->default(0);
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable();
            $table->date('warranty_expiry_date')->nullable();
            $table->string('image')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_allocatable')->default(true);
            $table->enum('status', ['allocated', 'unallocated', 'maintenance'])->default('unallocated');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'asset_code']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('ast_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('allocation_code');
            $table->foreignId('asset_id')->constrained('ast_assets')->cascadeOnDelete();
            $table->foreignId('receiver_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('allocated_qty')->default(1);
            $table->date('allocated_date');
            $table->text('reason')->nullable();
            $table->enum('status', ['active', 'revoked'])->default('active');
            $table->string('revoke_code')->nullable();
            $table->date('revoked_date')->nullable();
            $table->text('revoke_reason')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'allocation_code']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('ast_maintenances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('maintenance_code');
            $table->foreignId('asset_id')->constrained('ast_assets')->cascadeOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->text('details')->nullable();
            $table->text('maintenance_note')->nullable();
            $table->enum('status', ['pending', 'in_progress', 'completed'])->default('pending');
            $table->decimal('cost', 22, 4)->default(0);
            $table->date('start_date')->nullable();
            $table->date('completion_date')->nullable();
            $table->string('attachment')->nullable();
            $table->foreignId('expense_id')->nullable()->constrained('expenses')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'maintenance_code']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('ast_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('key');
            $table->text('value')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ast_settings');
        Schema::dropIfExists('ast_maintenances');
        Schema::dropIfExists('ast_allocations');
        Schema::dropIfExists('ast_assets');
        Schema::dropIfExists('ast_categories');
    }
};
