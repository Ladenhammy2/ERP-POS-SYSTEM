<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ───────────────────────────────────────────────
        // Chart of Accounts
        // ───────────────────────────────────────────────
        Schema::create('acc_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('account_number', 30);
            $table->string('name');
            $table->enum('account_type', ['asset', 'liability', 'equity', 'income', 'expense']);
            $table->string('account_sub_type', 100)->nullable();
            $table->foreignId('parent_id')->nullable()->constrained('acc_accounts')->nullOnDelete();
            $table->decimal('current_balance', 16, 4)->default(0);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('description')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'account_number']);
            $table->index(['company_id', 'branch_id']);
            $table->index('account_type');
        });

        // ───────────────────────────────────────────────
        // Journal Entry Headers
        // ───────────────────────────────────────────────
        Schema::create('acc_journals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('journal_no')->unique();
            $table->date('entry_date');
            $table->string('reference_number', 100)->nullable();
            $table->string('source_type', 50)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->text('memo')->nullable();
            $table->enum('status', ['posted', 'voided'])->default('posted');
            $table->foreignId('reversed_by_journal_id')->nullable()->constrained('acc_journals')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->index(['source_type', 'source_id']);
            $table->index(['company_id', 'branch_id']);
            $table->index('entry_date');
            $table->index('status');
        });

        // ───────────────────────────────────────────────
        // Ledger Line Items (debit/credit pairs)
        // ───────────────────────────────────────────────
        Schema::create('acc_journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_id')->constrained('acc_journals')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('acc_accounts')->restrictOnDelete();
            $table->decimal('debit', 16, 4)->default(0);
            $table->decimal('credit', 16, 4)->default(0);
            $table->string('memo')->nullable();
            $table->timestamps();

            $table->index('account_id');
        });

        // SQLite (test suite) cannot add a CHECK constraint via ALTER TABLE —
        // the one-line-per-side rule is enforced in LedgerService regardless.
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE acc_journal_lines ADD CONSTRAINT acc_journal_lines_amount_check CHECK ((debit > 0 AND credit = 0) OR (credit > 0 AND debit = 0))');
        }

        // ───────────────────────────────────────────────
        // Account Mappings (event key -> account)
        // ───────────────────────────────────────────────
        Schema::create('acc_account_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('key', 100);
            $table->foreignId('account_id')->constrained('acc_accounts')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'branch_id', 'key']);
        });

        // ───────────────────────────────────────────────
        // Accounting Periods (month close/lock)
        // ───────────────────────────────────────────────
        Schema::create('acc_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'year', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acc_periods');
        Schema::dropIfExists('acc_account_mappings');
        Schema::dropIfExists('acc_journal_lines');
        Schema::dropIfExists('acc_journals');
        Schema::dropIfExists('acc_accounts');
    }
};
