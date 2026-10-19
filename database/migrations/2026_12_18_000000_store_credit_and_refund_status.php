<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Store credit + refund settlement state.
 *
 * - `customers.credit_balance` tracks money the business owes a customer
 *   (issued when a sales-return refund is taken as STORE_CREDIT, redeemed
 *   later as a STORE_CREDIT sale payment). Ledger-side it sits in the
 *   Customer Deposits liability account via the tender.store_credit key.
 * - `customer_credit_transactions` is the audit/audit-trail per movement.
 * - `sale_refunds.status` distinguishes refunds that have actually paid out
 *   (CASH leaves the drawer immediately; bank/cheque/mobile may settle
 *   later and post through Refunds Payable until marked paid).
 */
return new class extends Migration
{
    private const PAYMENT_METHODS = ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED', 'DEPOSIT', 'STORE_CREDIT'];
    private const REFUND_METHODS = ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED', 'STORE_CREDIT'];

    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->decimal('credit_balance', 15, 4)->default(0)->after('opening_balance');
        });

        Schema::create('customer_credit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->enum('type', ['ISSUE', 'REDEEM', 'ADJUST']);
            $table->decimal('amount', 15, 4);
            $table->decimal('balance_after', 15, 4);
            // Polymorphic source — 'sale_refund' (issue), 'sale_payment'
            // (redeem), or 'manual' (adjustment).
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'customer_id']);
            $table->index(['source_type', 'source_id']);
        });

        Schema::table('sale_refunds', function (Blueprint $table) {
            $table->enum('status', ['PENDING', 'PAID'])->default('PAID')->after('amount');
            $table->timestamp('paid_at')->nullable()->after('status');
        });

        $this->setEnum('sale_payments', 'payment_method', self::PAYMENT_METHODS);
        $this->setEnum('sales_returns', 'refund_method', self::REFUND_METHODS, true);
        $this->setEnum('sale_refunds', 'payment_method', self::REFUND_METHODS);
    }

    public function down(): void
    {
        DB::table('sale_payments')->where('payment_method', 'STORE_CREDIT')->update(['payment_method' => 'CASH_UNLINKED']);
        DB::table('sales_returns')->where('refund_method', 'STORE_CREDIT')->update(['refund_method' => 'CASH_UNLINKED']);
        DB::table('sale_refunds')->where('payment_method', 'STORE_CREDIT')->update(['payment_method' => 'CASH_UNLINKED']);

        $this->setEnum('sale_payments', 'payment_method', ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED', 'DEPOSIT']);
        $this->setEnum('sales_returns', 'refund_method', ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED'], true);
        $this->setEnum('sale_refunds', 'payment_method', ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED']);

        Schema::table('sale_refunds', function (Blueprint $table) {
            $table->dropColumn(['status', 'paid_at']);
        });
        Schema::dropIfExists('customer_credit_transactions');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('credit_balance');
        });
    }

    private function setEnum(string $table, string $column, array $values, bool $nullable = false): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $list = implode(',', array_map(fn ($v) => "'{$v}'", $values));
            $null = $nullable ? 'NULL DEFAULT NULL' : 'NOT NULL';
            DB::statement("ALTER TABLE {$table} MODIFY COLUMN {$column} ENUM({$list}) {$null}");
            return;
        }

        Schema::table($table, function (Blueprint $t) use ($column, $values, $nullable) {
            $col = $t->enum($column, $values);
            if ($nullable) {
                $col->nullable();
            }
            $col->change();
        });
    }
};
