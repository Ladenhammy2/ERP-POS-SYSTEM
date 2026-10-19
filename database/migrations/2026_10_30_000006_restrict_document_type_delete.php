<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->dropForeign(['document_type_id']);
            $table->foreign('document_type_id')->references('id')->on('document_types')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->dropForeign(['document_type_id']);
            $table->foreign('document_type_id')->references('id')->on('document_types')->cascadeOnDelete();
        });
    }
};
