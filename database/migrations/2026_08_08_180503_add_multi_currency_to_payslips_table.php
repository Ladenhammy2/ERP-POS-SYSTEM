<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->decimal('basic_salary_2', 12, 2)->default(0)->after('currency_code');
            $table->string('currency_code_2', 3)->nullable()->after('basic_salary_2');
            $table->decimal('total_allowances_2', 12, 2)->default(0)->after('total_allowances');
            $table->decimal('total_deductions_2', 12, 2)->default(0)->after('total_deductions');
            $table->decimal('tax_amount_2', 12, 2)->default(0)->after('tax_amount');
            $table->decimal('gross_pay_2', 12, 2)->default(0)->after('gross_pay');
            $table->decimal('net_pay_2', 12, 2)->default(0)->after('net_pay');
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->dropColumn([
                'basic_salary_2',
                'currency_code_2',
                'total_allowances_2',
                'total_deductions_2',
                'tax_amount_2',
                'gross_pay_2',
                'net_pay_2',
            ]);
        });
    }
};
