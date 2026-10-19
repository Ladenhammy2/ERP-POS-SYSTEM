<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Alter sales table: add total_returned_amount column
        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('total_returned_amount', 16, 4)->default(0)->after('balance_due');
        });

        // Change status enum to include PARTIALLY_RETURNED and FULLY_RETURNED.
        // SQLite (used in tests) does not support MODIFY COLUMN, but it also
        // doesn't enforce enum CHECK constraints, so we only run this on MySQL.
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sales MODIFY COLUMN status ENUM('DRAFT','COMPLETED','PARTIALLY_RETURNED','FULLY_RETURNED','CANCELLED') NOT NULL DEFAULT 'COMPLETED'");
        }

        // 2. sales_returns header table
        Schema::create('sales_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('return_number')->unique();
            $table->foreignId('original_sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->date('return_date');

            $table->decimal('gross_subtotal', 16, 4)->default(0);
            $table->decimal('discount_total', 16, 4)->default(0);
            $table->decimal('net_subtotal', 16, 4)->default(0);
            $table->decimal('tax_total', 16, 4)->default(0);
            $table->decimal('return_total', 16, 4)->default(0);

            $table->decimal('refund_amount', 16, 4)->default(0);
            $table->enum('refund_method', ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED'])->nullable();
            $table->string('refund_reference_no')->nullable();

            $table->decimal('new_due', 16, 4)->default(0);

            $table->enum('reason', ['CUSTOMER_RETURN', 'DAMAGED', 'WRONG_PRODUCT', 'DEFECTIVE', 'WRONG_SIZE', 'OTHER'])->default('CUSTOMER_RETURN');
            $table->enum('status', ['DRAFT', 'COMPLETED', 'CANCELLED'])->default('COMPLETED');
            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->index('original_sale_id');
            $table->index('customer_id');
            $table->index('status');
        });

        // 3. sales_return_items table
        Schema::create('sales_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_return_id')->constrained('sales_returns')->cascadeOnDelete();
            $table->foreignId('original_sale_item_id')->constrained('sale_items')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('product_batches')->nullOnDelete();

            $table->decimal('quantity', 16, 4);
            $table->decimal('unit_price', 16, 4);
            $table->decimal('unit_cost', 16, 4)->default(0);

            $table->enum('discount_type', ['NONE', 'FIXED', 'PERCENTAGE'])->default('NONE');
            $table->decimal('discount_value', 16, 4)->default(0);
            $table->decimal('discount_amount', 16, 4)->default(0);

            $table->decimal('tax_rate', 8, 4)->default(0);
            $table->decimal('tax_amount', 16, 4)->default(0);
            $table->decimal('net_base', 16, 4)->default(0);
            $table->decimal('line_total', 16, 4)->default(0);

            $table->enum('return_condition', ['RESALABLE', 'DAMAGED', 'DEFECTIVE', 'EXPIRED', 'OTHER'])->default('RESALABLE');

            $table->timestamps();

            $table->index('sales_return_id');
            $table->index('original_sale_item_id');
            $table->index('product_id');
            $table->index('batch_id');
        });

        // 4. sale_refunds table
        Schema::create('sale_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('refund_no')->unique();
            $table->foreignId('sales_return_id')->constrained('sales_returns')->cascadeOnDelete();
            $table->foreignId('original_sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->date('refund_date');
            $table->decimal('amount', 16, 4)->default(0);
            $table->enum('payment_method', ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED']);
            $table->string('reference_no')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('sales_return_id');
            $table->index('original_sale_id');
            $table->index('refund_no');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_refunds');
        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');

        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('total_returned_amount');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sales MODIFY COLUMN status ENUM('DRAFT','COMPLETED','CANCELLED') NOT NULL DEFAULT 'COMPLETED'");
        }
    }
};
