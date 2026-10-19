<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Fix the unique index on master_product_stocks so that NULL branch_id
     * (company-level stock) is treated as a distinct value for uniqueness.
     *
     * MySQL treats NULL != NULL in unique indexes, meaning multiple rows with
     * the same company_id + product_id + branch_id=NULL could coexist.
     *
     * We add a regular branch_key column (= COALESCE(branch_id, 0)) and put
     * the unique index on (company_id, product_id, branch_key). A generated
     * column cannot be used here because branch_id has a foreign key
     * constraint, which MySQL prohibits in GENERATED ALWAYS AS expressions.
     * The column is kept in sync by the MasterProductStock model's saving hook.
     */
    public function up(): void
    {
        // Drop the old unique index if it exists.
        $indexListing = collect(Schema::getIndexListing('master_product_stocks'))->map(fn ($i) => strtolower($i))->all();
        if (in_array('master_product_stocks_company_product_branch_unique', $indexListing)) {
            Schema::table('master_product_stocks', function (Blueprint $table) {
                $table->dropUnique('master_product_stocks_company_product_branch_unique');
            });
        }

        // Add a regular branch_key column (not generated, due to FK limitation).
        if (!Schema::hasColumn('master_product_stocks', 'branch_key')) {
            Schema::table('master_product_stocks', function (Blueprint $table) {
                $table->unsignedBigInteger('branch_key')->default(0)->after('branch_id');
            });
        }

        // Backfill existing rows: branch_key = COALESCE(branch_id, 0).
        DB::table('master_product_stocks')->whereNull('branch_id')->update(['branch_key' => 0]);
        DB::table('master_product_stocks')->whereNotNull('branch_id')->update(['branch_key' => DB::raw('branch_id')]);

        // Create the new unique index using the branch_key column.
        $indexListing = collect(Schema::getIndexListing('master_product_stocks'))->map(fn ($i) => strtolower($i))->all();
        if (!in_array('mst_company_product_branch_unique', $indexListing)) {
            Schema::table('master_product_stocks', function (Blueprint $table) {
                $table->unique(['company_id', 'product_id', 'branch_key'], 'mst_company_product_branch_unique');
            });
        }
    }

    public function down(): void
    {
        $indexListing = collect(Schema::getIndexListing('master_product_stocks'))->map(fn ($i) => strtolower($i))->all();
        if (in_array('mst_company_product_branch_unique', $indexListing)) {
            Schema::table('master_product_stocks', function (Blueprint $table) {
                $table->dropUnique('mst_company_product_branch_unique');
            });
        }

        if (Schema::hasColumn('master_product_stocks', 'branch_key')) {
            Schema::table('master_product_stocks', function (Blueprint $table) {
                $table->dropColumn('branch_key');
            });
        }

        // Restore the original unique index (without branch_key).
        Schema::table('master_product_stocks', function (Blueprint $table) {
            $table->unique(['company_id', 'product_id', 'branch_id'], 'master_product_stocks_company_product_branch_unique');
        });
    }
};
