<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional repair deposits.
 *
 * A deposit is customer money held against a job before it is billed —
 * a liability until it is applied to the job's invoice (as a DEPOSIT sale
 * payment) or refunded. Balance = amount − applied_amount − refunded_amount;
 * every movement of that balance has its own row (applications, refunds).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rep_deposits')) {
            Schema::create('rep_deposits', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('client_request_id', 64)->nullable();
                $table->foreignId('job_sheet_id')->constrained('rep_job_sheets')->cascadeOnDelete();
                $table->string('deposit_no', 50);
                $table->decimal('amount', 15, 4);
                $table->decimal('applied_amount', 15, 4)->default(0);
                $table->decimal('refunded_amount', 15, 4)->default(0);
                $table->string('payment_method', 30);
                $table->unsignedBigInteger('payment_account_id')->nullable();
                $table->string('reference_no')->nullable();
                $table->string('notes', 1000)->nullable();
                $table->unsignedBigInteger('register_id')->nullable()->index();
                $table->unsignedBigInteger('register_movement_id')->nullable();
                $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'deposit_no']);
                $table->unique(['company_id', 'client_request_id']);
            });
        }

        if (! Schema::hasTable('rep_deposit_applications')) {
            Schema::create('rep_deposit_applications', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->foreignId('deposit_id')->constrained('rep_deposits')->cascadeOnDelete();
                $table->unsignedBigInteger('sale_id')->index();
                $table->unsignedBigInteger('sale_payment_id')->nullable();
                $table->decimal('amount', 15, 4);
                $table->timestamp('reversed_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rep_deposit_refunds')) {
            Schema::create('rep_deposit_refunds', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->string('client_request_id', 64)->nullable();
                $table->foreignId('deposit_id')->constrained('rep_deposits')->cascadeOnDelete();
                $table->decimal('amount', 15, 4);
                $table->string('payment_method', 30);
                $table->unsignedBigInteger('payment_account_id')->nullable();
                $table->unsignedBigInteger('register_id')->nullable();
                $table->unsignedBigInteger('register_movement_id')->nullable();
                $table->string('reason', 500);
                $table->foreignId('refunded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'client_request_id']);
            });
        }

        if (Schema::hasTable('rep_settings') && ! Schema::hasColumn('rep_settings', 'deposit_suggest_percent')) {
            Schema::table('rep_settings', function (Blueprint $table) {
                // Pre-fills the deposit form as % of the estimate; never enforced.
                $table->decimal('deposit_suggest_percent', 5, 2)->default(0);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rep_deposit_refunds');
        Schema::dropIfExists('rep_deposit_applications');
        Schema::dropIfExists('rep_deposits');
        if (Schema::hasColumn('rep_settings', 'deposit_suggest_percent')) {
            Schema::table('rep_settings', fn (Blueprint $table) => $table->dropColumn('deposit_suggest_percent'));
        }
    }
};
