<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Deposits (2500, liability) for companies seeded before deposits
 * existed. Adds the sub-type, the system account and the two mappings only
 * where missing — existing user mappings are never overwritten.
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
            if (Schema::hasTable('acc_account_sub_types')
                && ! DB::table('acc_account_sub_types')->where(['company_id' => $companyId, 'account_type' => 'liability', 'code' => 'customer_deposits'])->exists()) {
                DB::table('acc_account_sub_types')->insert([
                    'company_id' => $companyId, 'account_type' => 'liability', 'code' => 'customer_deposits',
                    'name' => 'Customer Deposits', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $accountId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => '2500'])->value('id');
            if (! $accountId) {
                $parentId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => '2000'])->value('id');
                $accountId = DB::table('acc_accounts')->insertGetId([
                    'company_id' => $companyId, 'branch_id' => null, 'account_number' => '2500',
                    'name' => 'Customer Deposits', 'account_type' => 'liability', 'account_sub_type' => 'customer_deposits',
                    'parent_id' => $parentId, 'is_system' => true, 'is_active' => true, 'is_payment_account' => false,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            foreach (['tender.deposit', 'sale.customer_deposits'] as $key) {
                if (! DB::table('acc_account_mappings')->where(['company_id' => $companyId, 'key' => $key])->whereNull('branch_id')->exists()) {
                    DB::table('acc_account_mappings')->insert([
                        'company_id' => $companyId, 'branch_id' => null, 'key' => $key, 'account_id' => $accountId,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Ledger history may reference 2500 — leave the account in place.
        if (Schema::hasTable('acc_account_mappings')) {
            DB::table('acc_account_mappings')->whereIn('key', ['tender.deposit', 'sale.customer_deposits'])->delete();
        }
    }
};
