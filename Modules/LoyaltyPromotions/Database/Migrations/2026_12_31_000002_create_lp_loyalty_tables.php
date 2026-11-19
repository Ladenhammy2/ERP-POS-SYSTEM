<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lp_loyalty_programs')) {
            Schema::create('lp_loyalty_programs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->unique();
                $table->boolean('is_active')->default(true);
                $table->string('program_name')->default('Loyalty Rewards');
                $table->decimal('earn_rate', 10, 4)->default(1.0000); // 1.0 = 1 pt per $1
                $table->decimal('point_value', 10, 4)->default(0.0100); // 100 pts = $1.00
                $table->integer('min_points_to_redeem')->default(100);
                $table->integer('max_points_per_order')->nullable();
                $table->decimal('max_discount_percentage', 5, 2)->default(100.00); // max 100% of order
                $table->integer('expiry_months')->nullable()->default(12); // null = never
                $table->string('rounding_rule')->default('ROUND'); // FLOOR, ROUND, CEIL
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('lp_loyalty_tiers')) {
            Schema::create('lp_loyalty_tiers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->string('name');
                $table->decimal('threshold', 14, 2)->default(0); // spend in rolling 12 months
                $table->decimal('earn_multiplier', 5, 2)->default(1.00); // 1.00x, 1.25x, etc.
                $table->string('color')->nullable()->default('#6366f1');
                $table->integer('priority')->default(0);
                $table->timestamps();

                $table->index(['company_id', 'priority']);
            });
        }

        if (! Schema::hasTable('lp_loyalty_accounts')) {
            Schema::create('lp_loyalty_accounts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('customer_id');
                $table->unsignedBigInteger('tier_id')->nullable();
                $table->integer('current_balance')->default(0);
                $table->integer('lifetime_points')->default(0);
                $table->decimal('lifetime_spent', 14, 2)->default(0);
                $table->dateTime('last_activity_at')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'customer_id']);
                $table->foreign('tier_id')->references('id')->on('lp_loyalty_tiers')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('lp_loyalty_ledger')) {
            Schema::create('lp_loyalty_ledger', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('account_id');
                $table->integer('delta'); // signed: +earn, -redeem, -expire, etc.
                $table->string('reason'); // EARN, REDEEM, REFUND_EARN_REVERSAL, REFUND_REDEEM_RESTORAL, EXPIRE, MANUAL_ADJUSTMENT
                $table->unsignedBigInteger('order_id')->nullable()->index(); // sale_id
                $table->string('device_id', 64)->nullable();
                $table->string('idempotency_key', 128)->nullable();
                $table->dateTime('expires_at')->nullable()->index();
                $table->integer('remaining')->default(0); // for FIFO earn tracking
                $table->string('notes', 500)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('account_id')->references('id')->on('lp_loyalty_accounts')->cascadeOnDelete();
                $table->unique(['company_id', 'idempotency_key']);
                $table->index(['account_id', 'expires_at', 'remaining']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lp_loyalty_ledger');
        Schema::dropIfExists('lp_loyalty_accounts');
        Schema::dropIfExists('lp_loyalty_tiers');
        Schema::dropIfExists('lp_loyalty_programs');
    }
};
