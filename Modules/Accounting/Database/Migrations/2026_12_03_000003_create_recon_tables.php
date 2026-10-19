<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bank / mobile-money statement reconciliation. A statement imports
 * external lines (bank or MM statement export) against a payment account;
 * each line is matched — auto or manually — to exactly one posted journal
 * line on that account. Confirming the statement records who closed the
 * period and leaves the match trail intact for audit.
 *
 * acc_recon_lines.amount is SIGNED: positive = money into the account
 * (matches a journal debit), negative = money out (matches a credit).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acc_recon_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('account_id')->constrained('acc_accounts')->cascadeOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('opening_balance', 20, 4)->default(0);
            $table->decimal('closing_balance', 20, 4)->nullable();
            $table->string('source', 30)->default('bank'); // bank | mobile_money | cash | other
            $table->string('status', 20)->default('open'); // open | confirmed
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'account_id', 'status']);
        });

        Schema::create('acc_recon_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('statement_id')->constrained('acc_recon_statements')->cascadeOnDelete();
            $table->date('line_date');
            $table->string('description', 500)->nullable();
            $table->string('reference', 100)->nullable();
            $table->decimal('amount', 20, 4); // signed: + in / - out
            $table->foreignId('matched_journal_line_id')->nullable()
                ->constrained('acc_journal_lines')->nullOnDelete();
            $table->string('match_type', 10)->nullable(); // auto | manual
            $table->timestamp('matched_at')->nullable();
            $table->timestamps();

            $table->index(['statement_id', 'line_date']);
            $table->index('matched_journal_line_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acc_recon_lines');
        Schema::dropIfExists('acc_recon_statements');
    }
};
