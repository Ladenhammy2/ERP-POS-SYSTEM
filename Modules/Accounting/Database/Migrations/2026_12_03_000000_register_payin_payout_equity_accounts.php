<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Split register pay-in/pay-out off the generic 3100 Owner's Equity line:
 * 3110 Owner Contributions / 3120 Owner Drawings (both equity, under 3000).
 * For companies seeded before the split, adds the sub-types and accounts,
 * then repoints the two mappings — but only where they still sit on the
 * factory default (account 3100). User remaps to anything else are kept.
 */
return new class extends Migration
{
    private const NEW_ACCOUNTS = [
        'register.payin' => ['3110', 'Owner Contributions', 'owner_contributions', 'Owner Contributions'],
        'register.payout' => ['3120', 'Owner Drawings', 'owner_drawings', 'Owner Drawings'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('acc_accounts') || ! Schema::hasTable('acc_account_mappings')) {
            return;
        }

        $now = now();
        $companyIds = DB::table('acc_accounts')->distinct()->pluck('company_id');

        foreach ($companyIds as $companyId) {
            $parentId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => '3000'])->value('id');
            $oldEquityId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => '3100'])->value('id');

            foreach (self::NEW_ACCOUNTS as $key => [$number, $name, $subType, $subTypeName]) {
                if (Schema::hasTable('acc_account_sub_types')
                    && ! DB::table('acc_account_sub_types')->where(['company_id' => $companyId, 'account_type' => 'equity', 'code' => $subType])->exists()) {
                    DB::table('acc_account_sub_types')->insert([
                        'company_id' => $companyId, 'account_type' => 'equity', 'code' => $subType,
                        'name' => $subTypeName, 'is_system' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }

                $accountId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => $number])->value('id');
                if (! $accountId) {
                    $accountId = DB::table('acc_accounts')->insertGetId([
                        'company_id' => $companyId, 'branch_id' => null, 'account_number' => $number,
                        'name' => $name, 'account_type' => 'equity', 'account_sub_type' => $subType,
                        'parent_id' => $parentId, 'is_system' => true, 'is_active' => true, 'is_payment_account' => false,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }

                DB::table('acc_account_mappings')
                    ->where(['company_id' => $companyId, 'key' => $key])
                    ->whereNull('branch_id')
                    ->where('account_id', $oldEquityId)
                    ->update(['account_id' => $accountId, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        // Ledger history may already reference the new accounts — leave them
        // in place; only mappings that still point at them revert to 3100.
        if (! Schema::hasTable('acc_accounts') || ! Schema::hasTable('acc_account_mappings')) {
            return;
        }

        $now = now();
        $companyIds = DB::table('acc_accounts')->distinct()->pluck('company_id');

        foreach ($companyIds as $companyId) {
            $oldEquityId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => '3100'])->value('id');

            foreach (self::NEW_ACCOUNTS as $key => [$number]) {
                $accountId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => $number])->value('id');
                if ($accountId && $oldEquityId) {
                    DB::table('acc_account_mappings')
                        ->where(['company_id' => $companyId, 'key' => $key])
                        ->whereNull('branch_id')
                        ->where('account_id', $accountId)
                        ->update(['account_id' => $oldEquityId, 'updated_at' => $now]);
                }
            }
        }
    }
};
