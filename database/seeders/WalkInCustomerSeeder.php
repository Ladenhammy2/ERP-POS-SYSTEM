<?php

namespace Database\Seeders;

use App\Models\POSbot\Customer;
use App\Models\Company;
use App\Models\Branch;
use Illuminate\Database\Seeder;

class WalkInCustomerSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::first();

        if (!$company) {
            return;
        }

        $branch = Branch::where('company_id', $company->id)->first();

        Customer::updateOrCreate(
            [
                'company_id' => $company->id,
                'code' => 'CU-0001',
            ],
            [
                'branch_id' => $branch?->id,
                'name' => 'Walk-in Customer',
                'type' => 'individual',
                'email' => null,
                'phone' => null,
                'address' => null,
                'opening_balance' => 0,
                'credit_limit' => 0,
                'payment_terms' => 0,
                'notes' => 'Default walk-in customer for POS transactions',
                'is_active' => true,
            ]
        );
    }
}
