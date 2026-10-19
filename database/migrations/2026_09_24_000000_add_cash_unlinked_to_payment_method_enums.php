<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add CASH_UNLINKED to the payment/refund method enums. Cash Unlinked is an
 * intentionally unassigned tender — it posts to Suspense until the payment is
 * linked to a real payment account via the Payment Accounts page.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ENUM widening is a MySQL/MariaDB concern — SQLite stores enum()
        // columns as plain text, so no alter is needed there.
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement("ALTER TABLE sale_payments MODIFY COLUMN payment_method ENUM('CASH','BANK_TRANSFER','CHEQUE','MOBILE_MONEY','CASH_UNLINKED') NOT NULL");
        DB::statement("ALTER TABLE purchase_payments MODIFY COLUMN payment_method ENUM('CASH','BANK_TRANSFER','CHEQUE','MOBILE_MONEY','CASH_UNLINKED') NOT NULL DEFAULT 'CASH'");
        DB::statement("ALTER TABLE expense_payments MODIFY COLUMN payment_method ENUM('CASH','BANK_TRANSFER','CHEQUE','MOBILE_MONEY','CARD','OTHER','CASH_UNLINKED') NOT NULL");
        DB::statement("ALTER TABLE sales_returns MODIFY COLUMN refund_method ENUM('CASH','BANK_TRANSFER','CHEQUE','MOBILE_MONEY','CASH_UNLINKED') NULL DEFAULT NULL");
        DB::statement("ALTER TABLE sale_refunds MODIFY COLUMN payment_method ENUM('CASH','BANK_TRANSFER','CHEQUE','MOBILE_MONEY','CASH_UNLINKED') NOT NULL");
    }

    public function down(): void
    {
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        // Rows already using CASH_UNLINKED would be truncated by shrinking the
        // enum — re-tag them as plain CASH first.
        foreach ([
            ['sale_payments', 'payment_method'],
            ['purchase_payments', 'payment_method'],
            ['expense_payments', 'payment_method'],
            ['sales_returns', 'refund_method'],
            ['sale_refunds', 'payment_method'],
        ] as [$table, $column]) {
            DB::table($table)->where($column, 'CASH_UNLINKED')->update([$column => 'CASH']);
        }

        DB::statement("ALTER TABLE sale_payments MODIFY COLUMN payment_method ENUM('CASH','BANK_TRANSFER','CHEQUE','MOBILE_MONEY') NOT NULL");
        DB::statement("ALTER TABLE purchase_payments MODIFY COLUMN payment_method ENUM('CASH','BANK_TRANSFER','CHEQUE','MOBILE_MONEY') NOT NULL DEFAULT 'CASH'");
        DB::statement("ALTER TABLE expense_payments MODIFY COLUMN payment_method ENUM('CASH','BANK_TRANSFER','CHEQUE','MOBILE_MONEY','CARD','OTHER') NOT NULL");
        DB::statement("ALTER TABLE sales_returns MODIFY COLUMN refund_method ENUM('CASH','BANK_TRANSFER','CHEQUE','MOBILE_MONEY') NULL DEFAULT NULL");
        DB::statement("ALTER TABLE sale_refunds MODIFY COLUMN payment_method ENUM('CASH','BANK_TRANSFER','CHEQUE','MOBILE_MONEY') NOT NULL");
    }
};
