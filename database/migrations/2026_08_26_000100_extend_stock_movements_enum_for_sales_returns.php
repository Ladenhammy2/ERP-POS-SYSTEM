<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE stock_movements MODIFY COLUMN movement_type ENUM('OPENING_STOCK','PURCHASE_RECEIPT','POS_SALE','SALE_REVERSAL','GRN_REVERSAL','CUSTOMER_RETURN','SUPPLIER_RETURN','ADJUSTMENT_ADD','ADJUSTMENT_SUBTRACT','TRANSFER_IN','TRANSFER_OUT','SALES_RETURN','SALES_RETURN_DAMAGED','SALES_RETURN_REVERSAL')");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE stock_movements MODIFY COLUMN movement_type ENUM('OPENING_STOCK','PURCHASE_RECEIPT','POS_SALE','CUSTOMER_RETURN','SUPPLIER_RETURN','ADJUSTMENT_ADD','ADJUSTMENT_SUBTRACT','TRANSFER_IN','TRANSFER_OUT')");
        }
    }
};
