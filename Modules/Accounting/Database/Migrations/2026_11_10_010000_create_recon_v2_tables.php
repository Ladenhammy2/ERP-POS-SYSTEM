<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bank / mobile-money statement reconciliation (v2).
 *
 * A statement imports external lines (bank / MM / cash-count export) against
 * a payment account. Each line is resolved exactly once:
 *   - MATCHED to a set of posted journal lines on that account via
 *     acc_recon_matches (one bank line ↔ many journal lines — daily cash /
 *     MM settlements aggregate many payments into one bank movement), or
 *   - BOOKED through a write-off draft journal for bank movements the
 *     ledger never saw (fees, direct deposits, corrections).
 * Confirming locks the statement once opening + Σ lines ties to the
 * declared closing AND every line is resolved.
 *
 * acc_recon_lines.amount is SIGNED: positive = money into the account
 * (matches journal debits), negative = money out (matches credits).
 *
 * acc_recon_matches.journal_line_id is UNIQUE — a journal line is claimed
 * by at most one statement line, ever, enforced at the DB level.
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
            $table->string('status', 20)->default('open'); // open | partial | matched | booked
            $table->foreignId('booked_journal_id')->nullable()
                ->constrained('acc_journals')->nullOnDelete();
            $table->string('import_hash', 64)->nullable(); // re-import dedupe
            $table->timestamps();

            $table->index(['statement_id', 'line_date']);
            $table->index(['statement_id', 'import_hash']);
        });

        Schema::create('acc_recon_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('statement_line_id')->constrained('acc_recon_lines')->cascadeOnDelete();
            // restrictOnDelete: posted journals are immutable so this never
            // fires — it exists to make a hypothetical hard-delete fail loud
            // instead of silently orphaning the match trail.
            $table->foreignId('journal_line_id')->constrained('acc_journal_lines')->restrictOnDelete();
            $table->string('match_type', 10); // auto | manual
            $table->foreignId('matched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('matched_at')->nullable();
            $table->timestamps();

            $table->unique('journal_line_id'); // one claim per journal line, globally
            $table->unique(['statement_line_id', 'journal_line_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acc_recon_matches');
        Schema::dropIfExists('acc_recon_lines');
        Schema::dropIfExists('acc_recon_statements');
    }
};
