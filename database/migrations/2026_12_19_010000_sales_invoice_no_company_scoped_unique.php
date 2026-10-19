<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Document numbers were declared globally unique, but NumberSequence
 * generates them per company — every second tenant's first document
 * collided (INV-YYYY-00001, SP-YYYY-00001, ...). Scope each constraint
 * to (company_id, number) so each tenant owns its own sequence.
 *
 * (Purchases, quotations, proformas, deliveries, expenses and HRM
 * document sequences share the same pattern — tracked separately.)
 */
return new class extends Migration
{
    /** [table => [new index name => columns]] */
    private array $constraints = [
        'sales'         => ['invoice_no'],
        'sale_payments' => ['payment_no'],
        'sales_returns' => ['return_number'],
        'sale_refunds'  => ['refund_no'],
    ];

    public function up(): void
    {
        foreach ($this->constraints as $table => $columns) {
            Schema::table($table, function (Blueprint $t) use ($columns) {
                $t->dropUnique($columns);
                $t->unique(array_merge(['company_id'], $columns));
            });
        }
    }

    public function down(): void
    {
        foreach ($this->constraints as $table => $columns) {
            Schema::table($table, function (Blueprint $t) use ($columns) {
                $t->dropUnique(array_merge(['company_id'], $columns));
                $t->unique($columns);
            });
        }
    }
};
