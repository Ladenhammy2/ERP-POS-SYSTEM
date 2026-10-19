<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_payments', function (Blueprint $table) {
            $table->decimal('tendered_amount', 16, 4)->nullable()->after('amount');
            $table->decimal('change_given', 16, 4)->nullable()->after('tendered_amount');
        });

        // Backfill: payments recorded before change tracking stored the full
        // tendered amount in sale_payments.amount. Reclassify the excess as
        // change so applied payments, balances and register cash stay correct.
        $overpaidSales = DB::table('sales')
            ->whereRaw('amount_paid > grand_total')
            ->get(['id', 'amount_paid', 'grand_total']);

        foreach ($overpaidSales as $sale) {
            $remaining = round((float) $sale->amount_paid - (float) $sale->grand_total, 4);

            $payments = DB::table('sale_payments')
                ->where('sale_id', $sale->id)
                ->orderByDesc('id')
                ->get();

            foreach ($payments as $payment) {
                if ($remaining <= 0) {
                    break;
                }

                $change = min((float) $payment->amount, $remaining);

                DB::table('sale_payments')->where('id', $payment->id)->update([
                    'tendered_amount' => $payment->amount,
                    'change_given' => $change,
                    'amount' => round((float) $payment->amount - $change, 4),
                ]);

                $remaining = round($remaining - $change, 4);
            }

            DB::table('sales')->where('id', $sale->id)->update([
                'amount_paid' => $sale->grand_total,
                'balance_due' => 0,
            ]);
        }

        DB::table('sales')->where('balance_due', '<', 0)->update(['balance_due' => 0]);
    }

    public function down(): void
    {
        Schema::table('sale_payments', function (Blueprint $table) {
            $table->dropColumn(['tendered_amount', 'change_given']);
        });
    }
};
