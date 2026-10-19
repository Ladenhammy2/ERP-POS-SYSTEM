<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // Percentage, e.g. 10.0000 = 10%. Groups store the sum of their
            // sub-taxes so reads never need the pivot to resolve a headline rate.
            $table->decimal('rate', 8, 4)->default(0);
            $table->boolean('is_group')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'name']);
            $table->index(['company_id', 'is_active']);
        });

        Schema::create('tax_group_sub_taxes', function (Blueprint $table) {
            $table->foreignId('tax_group_id')->constrained('tax_rates')->cascadeOnDelete();
            $table->foreignId('sub_tax_id')->constrained('tax_rates')->cascadeOnDelete();
            $table->primary(['tax_group_id', 'sub_tax_id']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('tax_rate_id')->nullable()->after('tax_inclusive')
                ->constrained('tax_rates')->nullOnDelete();
            $table->enum('tax_type', ['inclusive', 'exclusive'])->default('exclusive')->after('tax_rate_id');
        });

        // Which rate object produced the stored tax_rate/tax_amount snapshot.
        // Nullable — legacy rows and untaxed lines stay NULL; deleting a rate
        // must never rewrite history.
        foreach (['sale_items', 'purchase_order_items', 'quotation_items', 'proforma_items', 'sales_return_items'] as $itemTable) {
            Schema::table($itemTable, function (Blueprint $table) {
                $table->foreignId('tax_rate_id')->nullable()->after('tax_rate')
                    ->constrained('tax_rates')->nullOnDelete();
            });
        }

        foreach (['sales', 'purchase_orders'] as $headerTable) {
            Schema::table($headerTable, function (Blueprint $table) {
                $table->foreignId('order_tax_rate_id')->nullable()->after('order_tax_amount')
                    ->constrained('tax_rates')->nullOnDelete();
            });
        }

        // Backfill: one rate row per legacy tax_class per company, then map
        // products. The 'standard' rate percent is jurisdiction-specific —
        // seeded from POS_STANDARD_TAX_RATE (default 0) rather than invented;
        // admins set the real % in the Tax Rates UI.
        $standardRate = (float) env('POS_STANDARD_TAX_RATE', 0);
        $now = now();

        $companies = DB::table('companies')->pluck('id');
        foreach ($companies as $companyId) {
            $ids = [];
            foreach ([
                'standard' => ['name' => 'Standard Rate', 'rate' => $standardRate],
                'zero_rated' => ['name' => 'Zero Rated', 'rate' => 0],
                'exempt' => ['name' => 'Exempt', 'rate' => 0],
            ] as $class => $spec) {
                $existing = DB::table('tax_rates')
                    ->where('company_id', $companyId)->where('name', $spec['name'])->value('id');
                $ids[$class] = $existing ?: DB::table('tax_rates')->insertGetId([
                    'company_id' => $companyId,
                    'name' => $spec['name'],
                    'rate' => $spec['rate'],
                    'is_group' => false,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            foreach ($ids as $class => $rateId) {
                DB::table('products')
                    ->where('company_id', $companyId)
                    ->where('tax_class', $class)
                    ->whereNull('tax_rate_id')
                    ->update(['tax_rate_id' => $rateId]);
            }

            DB::table('products')
                ->where('company_id', $companyId)
                ->where('tax_inclusive', true)
                ->update(['tax_type' => 'inclusive']);
        }
    }

    public function down(): void
    {
        foreach (['sales', 'purchase_orders'] as $headerTable) {
            Schema::table($headerTable, function (Blueprint $table) {
                $table->dropForeign(['order_tax_rate_id']);
                $table->dropColumn('order_tax_rate_id');
            });
        }

        foreach (['sale_items', 'purchase_order_items', 'quotation_items', 'proforma_items', 'sales_return_items'] as $itemTable) {
            Schema::table($itemTable, function (Blueprint $table) {
                $table->dropForeign(['tax_rate_id']);
                $table->dropColumn('tax_rate_id');
            });
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['tax_rate_id']);
            $table->dropColumn(['tax_rate_id', 'tax_type']);
        });

        Schema::dropIfExists('tax_group_sub_taxes');
        Schema::dropIfExists('tax_rates');
    }
};
