<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SA-08 — per-company coupon redemption ledger.
 *
 * `used_count` alone can't stop one tenant re-redeeming a launch coupon
 * on every billing cycle. The unique (coupon_id, company_id) key makes
 * "one redemption per company per code" atomic — concurrent checkouts
 * serialize on the index, and a rejected/superseded attempt deletes its
 * row so a declined redemption never bars a legitimate retry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sa_coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained('sa_coupons')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('sa_subscriptions')->nullOnDelete();
            $table->timestamps();

            $table->unique(['coupon_id', 'company_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sa_coupon_redemptions');
    }
};
