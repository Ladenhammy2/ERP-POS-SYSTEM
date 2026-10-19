<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AC2 — split non-advance payroll deductions out of 2300 Payroll Payable:
 * 2350 Payroll Deductions Payable (liability, under 2000) + the
 * payroll.deductions_payable mapping. For companies seeded before the
 * split, inserts the account and the company-level mapping only where the
 * key is absent — user remaps are never overwritten.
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
            $parentId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => '2000'])->value('id');

            if (Schema::hasTable('acc_account_sub_types')
                && ! DB::table('acc_account_sub_types')->where(['company_id' => $companyId, 'account_type' => 'liability', 'code' => 'deductions_payable'])->exists()) {
                DB::table('acc_account_sub_types')->insert([
                    'company_id' => $companyId, 'account_type' => 'liability', 'code' => 'deductions_payable',
                    'name' => 'Payroll Deductions Payable', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $accountId = DB::table('acc_accounts')->where(['company_id' => $companyId, 'account_number' => '2350'])->value('id');
            if (! $accountId) {
                $accountId = DB::table('acc_accounts')->insertGetId([
                    'company_id' => $companyId, 'branch_id' => null, 'account_number' => '2350',
                    'name' => 'Payroll Deductions Payable', 'account_type' => 'liability', 'account_sub_type' => 'deductions_payable',
                    'parent_id' => $parentId, 'is_system' => true, 'is_active' => true, 'is_payment_account' => false,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            DB::table('acc_account_mappings')->updateOrInsert(
                ['company_id' => $companyId, 'branch_id' => null, 'key' => 'payroll.deductions_payable'],
                ['account_id' => $accountId, 'created_at' => $now, 'updated_at' => $now]
            );
        }
    }

    public function down(): void
    {
        // Journal lines may already reference the account — leave it in
        // place; only the company-level mapping rows are removed.
        if (! Schema::hasTable('acc_account_mappings')) {
            return;
        }

        DB::table('acc_account_mappings')->where('key', 'payroll.deductions_payable')->whereNull('branch_id')->delete();
    }
};
