<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Superadmin module tables — sa_* prefix, never dropped on module removal.
 * Reinstalling the module resumes with subscription data intact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sa_packages', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('price', 15, 4)->default(0);
            $table->string('interval', 10)->default('month'); // month | year
            $table->unsignedInteger('trial_days')->default(0);
            $table->unsignedInteger('grace_days')->default(3);
            $table->unsignedInteger('branch_limit')->nullable();   // null = unlimited
            $table->unsignedInteger('user_limit')->nullable();
            $table->unsignedInteger('product_limit')->nullable();
            $table->unsignedInteger('invoice_limit')->nullable();  // per billing cycle
            $table->json('enabled_modules')->nullable();           // null = all modules
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('sa_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('package_id')->constrained('sa_packages')->restrictOnDelete();
            $table->string('status', 20)->default('trial'); // trial|active|pending|expired|cancelled
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->unsignedBigInteger('coupon_id')->nullable();
            $table->decimal('discount_amount', 15, 4)->default(0);
            $table->decimal('price_paid', 15, 4)->default(0);
            $table->unsignedTinyInteger('expiry_notice_stage')->default(0); // bitmask of warnings sent
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['status', 'ends_at']);
        });

        Schema::create('sa_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('sa_subscriptions')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->decimal('amount', 15, 4);
            $table->string('method', 30)->default('offline');
            $table->string('reference')->nullable();
            $table->string('proof_path')->nullable();
            $table->string('status', 20)->default('pending'); // pending|approved|rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
        });

        Schema::create('sa_coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('discount_type', 10)->default('percent'); // percent|fixed
            $table->decimal('amount', 15, 4);
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('sa_affiliates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('code')->unique();
            $table->decimal('commission_rate', 5, 2)->default(10); // percent
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('sa_referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('affiliate_id')->constrained('sa_affiliates')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->timestamps();

            $table->unique('company_id'); // a company is referred once
        });

        Schema::create('sa_commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('affiliate_id')->constrained('sa_affiliates')->cascadeOnDelete();
            $table->foreignId('payment_id')->constrained('sa_payments')->cascadeOnDelete();
            $table->decimal('amount', 15, 4);
            $table->string('status', 20)->default('pending'); // pending|paid
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sa_company_meta', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sa_company_meta');
        Schema::dropIfExists('sa_commissions');
        Schema::dropIfExists('sa_referrals');
        Schema::dropIfExists('sa_affiliates');
        Schema::dropIfExists('sa_coupons');
        Schema::dropIfExists('sa_payments');
        Schema::dropIfExists('sa_subscriptions');
        Schema::dropIfExists('sa_packages');
    }
};
