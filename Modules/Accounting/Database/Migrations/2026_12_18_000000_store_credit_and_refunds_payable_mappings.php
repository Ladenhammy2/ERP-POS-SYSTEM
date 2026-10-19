<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Store credit + pending refunds for companies seeded before they existed.
 *
 * - `tender.store_credit` → Customer Deposits (2500): the liability account
 *   already exists; only the mapping is added.
 * - `sale.refunds_payable` → new Refunds Payable (2510, liability):
 *   non-cash refunds post here until the refund is marked paid.
 * Existing user mappings are never overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('acc_accounts') || ! Schema::hasTable('acc_account_mappings')) {
            return;
        }

        $now = now();
        $companyIds = DB::table('acc_accounts')->distinct()->pluck('company_id');

        foreach ($companyIds as $companyId) {
            $depositsId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => '2500'])->value('id');

            if ($depositsId
                && ! DB::table('acc_account_mappings')->where(['company_id' => $companyId, 'key' => 'tender.store_credit'])->whereNull('branch_id')->exists()) {
                DB::table('acc_account_mappings')->insert([
                    'company_id' => $companyId, 'branch_id' => null, 'key' => 'tender.store_credit', 'account_id' => $depositsId,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            if (Schema::hasTable('acc_account_sub_types')
                && ! DB::table('acc_account_sub_types')->where(['company_id' => $companyId, 'account_type' => 'liability', 'code' => 'refunds_payable'])->exists()) {
                DB::table('acc_account_sub_types')->insert([
                    'company_id' => $companyId, 'account_type' => 'liability', 'code' => 'refunds_payable',
                    'name' => 'Refunds Payable', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $refundsId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => '2510'])->value('id');
            if (! $refundsId) {
                $parentId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => '2000'])->value('id');
                $refundsId = DB::table('acc_accounts')->insertGetId([
                    'company_id' => $companyId, 'branch_id' => null, 'account_number' => '2510',
                    'name' => 'Refunds Payable', 'account_type' => 'liability', 'account_sub_type' => 'refunds_payable',
                    'parent_id' => $parentId, 'is_system' => true, 'is_active' => true, 'is_payment_account' => false,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            if (! DB::table('acc_account_mappings')->where(['company_id' => $companyId, 'key' => 'sale.refunds_payable'])->whereNull('branch_id')->exists()) {
                DB::table('acc_account_mappings')->insert([
                    'company_id' => $companyId, 'branch_id' => null, 'key' => 'sale.refunds_payable', 'account_id' => $refundsId,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('acc_account_mappings')) {
            DB::table('acc_account_mappings')->whereIn('key', ['tender.store_credit', 'sale.refunds_payable'])->delete();
        }
    }
};
