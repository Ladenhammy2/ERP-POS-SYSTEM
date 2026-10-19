<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Durable flag for swallowed posting failures. When PostingService::safely
     * catches an exception, it records (company_id, source_type, source_id) here
     * instead of leaving the gap visible only in the log. A successful post
     * clears the row; the integrity screen reads it to explain why a record
     * never reached the ledger.
     */
    public function up(): void
    {
        Schema::create('acc_posting_failures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('source_type', 50);
            $table->unsignedBigInteger('source_id');
            $table->text('error');
            $table->timestamps();

            $table->unique(['company_id', 'source_type', 'source_id'], 'acc_posting_failures_source_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acc_posting_failures');
    }
};
