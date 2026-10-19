<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('employee_document_id')->nullable();
            $table->unsignedBigInteger('document_version_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->enum('action', [
                'uploaded',
                'viewed',
                'approved',
                'rejected',
                'requested_changes',
                'downloaded',
                'replaced',
                'superseded',
                'expired',
                'withdrawn',
                'deleted',
                'archived',
            ]);
            $table->string('old_status')->nullable();
            $table->string('new_status')->nullable();
            $table->text('reason')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('employee_document_id')->references('id')->on('employee_documents')->cascadeOnDelete();
            $table->foreign('document_version_id')->references('id')->on('document_versions')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            $table->index(['company_id', 'action']);
            $table->index('employee_document_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_audit_logs');
    }
};
