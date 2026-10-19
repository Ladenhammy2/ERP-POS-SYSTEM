<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One-time backfill: set branch_id on stock_movements from their source
 * documents (GRNs for purchase receipts / GRN reversals, sales for POS sales
 * and sale reversals, stock adjustment headers for adjustments, opening stock
 * headers for opening stock) so that historical records are correctly
 * branch-scoped.
 *
 * Previously, StockMovement::log() fell back to session('current_branch_id')
 * (null at company level), so branch-specific purchases/sales/adjustments/
 * opening stock were recorded against the Head Office (null branch_id)
 * instead of the actual branch.
 */
return new class extends Migration
{
    public function up(): void
    {
        // These backfill statements use MySQL-specific UPDATE ... INNER JOIN
        // syntax. Skip on non-MySQL drivers (e.g. SQLite in tests) where there
        // is no existing data to backfill anyway.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Purchase receipts & GRN reversals -> take branch_id from the GRN,
        // falling back to the PO's branch_id (via the GRN's purchase_order_id)
        // for older GRNs that were not branch-scoped yet. Matched by
        // grn_number = stock_movements.reference_no.
        DB::statement(<<<'SQL'
            UPDATE stock_movements
            INNER JOIN goods_received_notes ON goods_received_notes.grn_number = stock_movements.reference_no
            LEFT JOIN purchase_orders ON purchase_orders.id = goods_received_notes.purchase_order_id
            SET stock_movements.branch_id = COALESCE(goods_received_notes.branch_id, purchase_orders.branch_id)
            WHERE stock_movements.branch_id IS NULL
              AND stock_movements.reference_type IN ('GRN', 'GRN_DELETE', 'PO_DELETE')
              AND stock_movements.movement_type IN ('PURCHASE_RECEIPT', 'GRN_REVERSAL')
              AND COALESCE(goods_received_notes.branch_id, purchase_orders.branch_id) IS NOT NULL
        SQL);

        // POS sales & sale reversals -> take branch_id from the sale
        // (matched by invoice_no = stock_movements.reference_no).
        DB::statement(<<<'SQL'
            UPDATE stock_movements
            INNER JOIN sales ON sales.invoice_no = stock_movements.reference_no
            SET stock_movements.branch_id = sales.branch_id
            WHERE stock_movements.branch_id IS NULL
              AND stock_movements.reference_type IN ('SALE', 'SALE_EDIT', 'SALE_DELETE', 'SALE_TO_QUOTATION')
              AND stock_movements.movement_type IN ('POS_SALE', 'SALE_REVERSAL')
              AND sales.branch_id IS NOT NULL
        SQL);

        // Stock adjustments -> take branch_id from the adjustment header
        // (matched by reference_no = stock_movements.reference_no).
        DB::statement(<<<'SQL'
            UPDATE stock_movements
            INNER JOIN stock_adjustment_headers ON stock_adjustment_headers.reference_no = stock_movements.reference_no
            SET stock_movements.branch_id = stock_adjustment_headers.branch_id
            WHERE stock_movements.branch_id IS NULL
              AND stock_movements.reference_type = 'ADJUSTMENT'
              AND stock_movements.movement_type IN ('ADJUSTMENT_ADD', 'ADJUSTMENT_SUBTRACT')
              AND stock_adjustment_headers.branch_id IS NOT NULL
        SQL);

        // Opening stock -> take branch_id from the opening stock header
        // (matched by reference_no = stock_movements.reference_no).
        DB::statement(<<<'SQL'
            UPDATE stock_movements
            INNER JOIN opening_stock_headers ON opening_stock_headers.reference_no = stock_movements.reference_no
            SET stock_movements.branch_id = opening_stock_headers.branch_id
            WHERE stock_movements.branch_id IS NULL
              AND stock_movements.reference_type = 'OPENING_STOCK'
              AND stock_movements.movement_type = 'OPENING_STOCK'
              AND opening_stock_headers.branch_id IS NOT NULL
        SQL);
    }

    public function down(): void
    {
        // Irreversible data backfill — no down migration.
    }
};
