<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lp_promotions')) {
            Schema::create('lp_promotions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->string('name');
                $table->string('type')->default('PERCENTAGE_DISCOUNT'); // PERCENTAGE_DISCOUNT, FIXED_DISCOUNT, BOGO, BUNDLE, CHEAPEST_FREE, TIER_DISCOUNT
                $table->string('status')->default('ACTIVE'); // DRAFT, ACTIVE, PAUSED, EXPIRED
                $table->dateTime('starts_at')->nullable();
                $table->dateTime('ends_at')->nullable();
                $table->json('schedule_json')->nullable();
                $table->json('scope_json')->nullable();
                $table->integer('priority')->default(0);
                $table->string('stack_group')->nullable();
                $table->boolean('exclusive')->default(false);
                $table->boolean('requires_code')->default(false);
                $table->unsignedBigInteger('min_tier_id')->nullable();
                $table->integer('max_redemptions')->nullable();
                $table->integer('redemptions_count')->default(0);
                $table->integer('max_per_customer')->nullable();
                $table->json('conditions_json')->nullable();
                $table->json('effects_json')->nullable();
                $table->integer('version')->default(1);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['company_id', 'status']);
                $table->index(['company_id', 'starts_at', 'ends_at']);
            });
        }

        if (! Schema::hasTable('lp_promo_codes')) {
            Schema::create('lp_promo_codes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('promotion_id');
                $table->string('code');
                $table->boolean('single_use')->default(false);
                $table->unsignedBigInteger('customer_id')->nullable()->index();
                $table->integer('redemptions_count')->default(0);
                $table->integer('max_redemptions')->nullable();
                $table->dateTime('expires_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['company_id', 'code']);
                $table->foreign('promotion_id')->references('id')->on('lp_promotions')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lp_promo_codes');
        Schema::dropIfExists('lp_promotions');
    }
};
