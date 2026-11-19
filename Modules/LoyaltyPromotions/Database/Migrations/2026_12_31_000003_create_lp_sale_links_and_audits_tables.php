<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lp_sale_promotions')) {
            Schema::create('lp_sale_promotions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('sale_id')->index();
                $table->unsignedBigInteger('promotion_id')->index();
                $table->unsignedBigInteger('promo_code_id')->nullable();
                $table->string('code')->nullable();
                $table->decimal('amount', 14, 4)->default(0);
                $table->string('label')->default('Promotion');
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('sale_id')->references('id')->on('sales')->cascadeOnDelete();
                $table->foreign('promotion_id')->references('id')->on('lp_promotions')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('lp_sale_item_discounts')) {
            Schema::create('lp_sale_item_discounts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('sale_item_id')->index();
                $table->unsignedBigInteger('promotion_id')->index();
                $table->decimal('amount', 14, 4)->default(0);
                $table->string('type')->default('LINE_DISCOUNT');
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('sale_item_id')->references('id')->on('sale_items')->cascadeOnDelete();
                $table->foreign('promotion_id')->references('id')->on('lp_promotions')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('lp_offline_audits')) {
            Schema::create('lp_offline_audits', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('sale_id')->nullable()->index();
                $table->string('device_id', 64)->nullable();
                $table->string('offline_ref', 64)->nullable();
                $table->string('type'); // SINGLE_USE_REUSED, POINTS_OVERDRAFT, PROMO_VERSION_MISMATCH, TOTAL_DISCREPANCY
                $table->json('details_json')->nullable();
                $table->string('status')->default('FLAGGED'); // FLAGGED, REVIEWED, RESOLVED
                $table->timestamps();

                $table->index(['company_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lp_offline_audits');
        Schema::dropIfExists('lp_sale_item_discounts');
        Schema::dropIfExists('lp_sale_promotions');
    }
};
