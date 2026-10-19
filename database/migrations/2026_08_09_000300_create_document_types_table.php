<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_types', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->enum('category', [
                'identity',
                'employment',
                'education',
                'tax',
                'payroll',
                'compliance',
                'medical',
                'performance',
                'disciplinary',
                'training',
                'other',
            ])->default('other');
            $table->text('description')->nullable();
            $table->boolean('is_required')->default(false);
            $table->json('applicable_employment_types')->nullable();
            $table->json('allowed_extensions')->nullable();
            $table->integer('max_file_size_kb')->default(5120);
            $table->boolean('requires_expiry')->default(false);
            $table->integer('expiry_warning_days')->default(90);
            $table->boolean('requires_approval')->default(true);
            $table->boolean('allow_replacement')->default(true);
            $table->boolean('allow_multiple')->default(false);
            $table->integer('retention_years')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->index(['company_id', 'is_active']);
            $table->unique(['company_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_types');
    }
};
