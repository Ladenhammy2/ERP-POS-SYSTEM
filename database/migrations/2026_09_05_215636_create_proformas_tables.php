<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Proforma invoices — preliminary bills of sale sent to customers before
     * the actual sale is finalized. Proformas do NOT affect stock, payments,
     * or accounting. They can be converted to a real sale when the customer
     * confirms.
     */
    public function up(): void
    {
        Schema::create('proformas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('proforma_number')->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('sales_person_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('proforma_date');
            $table->date('valid_until')->nullable();

            $table->enum('status', ['DRAFT', 'SENT', 'ACCEPTED', 'REJECTED', 'EXPIRED', 'CONVERTED'])->default('DRAFT');

            // Aggregate Financial Summaries
            $table->decimal('gross_subtotal', 16, 4)->default(0);
            $table->decimal('discount_total', 16, 4)->default(0);
            $table->decimal('net_subtotal', 16, 4)->default(0);
            $table->decimal('tax_total', 16, 4)->default(0);
            $table->decimal('grand_total', 16, 4)->default(0);

            $table->string('payment_terms')->nullable();
            $table->date('expected_ship_date')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('converted_sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->index('customer_id');
            $table->index('status');
            $table->index('proforma_number');
        });

        Schema::create('proforma_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proforma_id')->constrained('proformas')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();

            $table->decimal('quantity', 16, 4);
            $table->decimal('unit_price', 16, 4);

            // Line-Item Discount Fields
            $table->enum('discount_type', ['NONE', 'FIXED', 'PERCENTAGE'])->default('NONE');
            $table->decimal('discount_value', 16, 4)->default(0);
            $table->decimal('discount_amount', 16, 4)->default(0);

            // Tax & Totals
            $table->decimal('tax_rate', 8, 4)->default(0);
            $table->decimal('tax_amount', 16, 4)->default(0);
            $table->decimal('net_base', 16, 4)->default(0);
            $table->decimal('line_total', 16, 4)->default(0);

            $table->timestamps();

            $table->index('proforma_id');
            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proforma_items');
        Schema::dropIfExists('proformas');
    }
};
