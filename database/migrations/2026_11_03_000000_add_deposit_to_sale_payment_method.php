<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DEPOSIT = a sale payment settled from money the customer paid earlier
 * (e.g. a repair deposit). It is NOT a fresh tender: no cash enters a
 * drawer (register Z-reports only count CASH/CASH_UNLINKED) and the ledger
 * debits Customer Deposits (tender.deposit) instead of a cash account.
 */
return new class extends Migration
{
    private const WITH = ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED', 'DEPOSIT'];
    private const WITHOUT = ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED'];

    public function up(): void
    {
        $this->setEnum(self::WITH);
    }

    public function down(): void
    {
        DB::table('sale_payments')->where('payment_method', 'DEPOSIT')->update(['payment_method' => 'CASH_UNLINKED']);
        $this->setEnum(self::WITHOUT);
    }

    private function setEnum(array $values): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $list = implode(',', array_map(fn ($v) => "'{$v}'", $values));
            DB::statement("ALTER TABLE sale_payments MODIFY COLUMN payment_method ENUM({$list}) NOT NULL");

            return;
        }

        // SQLite enforces enum() as a CHECK constraint — rebuild the column.
        Schema::table('sale_payments', function (Blueprint $table) use ($values) {
            $table->enum('payment_method', $values)->change();
        });
    }
};
