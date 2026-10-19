<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('company_id')
                ->constrained('branches')->nullOnDelete();
            $table->index(['company_id', 'branch_id']);
        });

        // Backfill from the purchase order's branch so historical supplier
        // payments become branch-attributed (and their journals repairable
        // by branch-restricted users once reposted).
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('UPDATE purchase_payments SET branch_id = (SELECT branch_id FROM purchase_orders WHERE purchase_orders.id = purchase_payments.purchase_order_id)');
        } else {
            DB::statement('UPDATE purchase_payments pp JOIN purchase_orders po ON po.id = pp.purchase_order_id SET pp.branch_id = po.branch_id');
        }
    }

    public function down(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'branch_id']);
            $table->dropConstrainedForeignId('branch_id');
        });
    }
};
