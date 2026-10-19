<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Products become company-scoped (branch_id = NULL) instead of branch-scoped.
     * The product catalog is shared across all branches; stock remains per-location.
     */
    public function up(): void
    {
        // Set all existing products to company-level (branch_id = NULL).
        DB::table('products')->whereNotNull('branch_id')->update(['branch_id' => null]);

        if (DB::getDriverName() === 'sqlite') {
            // SQLite cannot drop a column that is part of a FK definition.
            // Drop the composite index (no FK on SQLite), leave the nullable
            // column in place (all values are NULL). The BelongsToCompany
            // branch scope treats NULL branch_id as company-level.
            $indexListing = collect(Schema::getIndexListing('products'))->map(fn ($i) => strtolower($i))->all();
            if (in_array('products_company_id_branch_id_index', $indexListing)) {
                Schema::table('products', function (Blueprint $table) {
                    $table->dropIndex(['company_id', 'branch_id']);
                });
            }
        } else {
            // On MySQL, the composite index (company_id, branch_id) is used
            // by the company_id FK as its supporting index. We must add a
            // standalone index on company_id first so the FK can use it,
            // then drop the composite index, then drop the branch_id column.

            // Add a standalone index on company_id for the company_id FK.
            $indexListing = collect(Schema::getIndexListing('products'))->map(fn ($i) => strtolower($i))->all();
            if (!in_array('products_company_id_index', $indexListing)) {
                Schema::table('products', function (Blueprint $table) {
                    $table->index('company_id', 'products_company_id_index');
                });
            }

            // Drop the branch_id FK if it still exists (it may have been
            // removed by a previous partial migration run).
            $fkExists = collect(DB::select("
                SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'products'
                  AND CONSTRAINT_NAME = 'products_branch_id_foreign'
                  AND CONSTRAINT_TYPE = 'FOREIGN KEY'
            "))->isNotEmpty();

            if ($fkExists) {
                Schema::table('products', function (Blueprint $table) {
                    $table->dropForeign('products_branch_id_foreign');
                });
            }

            Schema::table('products', function (Blueprint $table) {
                $table->dropIndex(['company_id', 'branch_id']);
                $table->dropColumn('branch_id');
            });
        }
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete()->after('company_id');
            $table->index(['company_id', 'branch_id']);
        });
    }
};
