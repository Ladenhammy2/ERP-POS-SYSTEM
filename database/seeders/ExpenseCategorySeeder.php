<?php

namespace Database\Seeders;

use App\Models\POSbot\ExpenseCategory;
use App\Models\Company;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Session;

class ExpenseCategorySeeder extends Seeder
{
    public function run(): void
    {
        $defaultCategories = [
            ['name' => 'Rent', 'code' => 'RENT'],
            ['name' => 'Electricity', 'code' => 'ELEC'],
            ['name' => 'Water', 'code' => 'WATER'],
            ['name' => 'Internet', 'code' => 'NET'],
            ['name' => 'Telephone', 'code' => 'TEL'],
            ['name' => 'Fuel', 'code' => 'FUEL'],
            ['name' => 'Transport', 'code' => 'TRANS'],
            ['name' => 'Salaries', 'code' => 'SAL'],
            ['name' => 'Wages', 'code' => 'WAGE'],
            ['name' => 'Office Supplies', 'code' => 'OFC'],
            ['name' => 'Stationery', 'code' => 'STAT'],
            ['name' => 'Cleaning', 'code' => 'CLN'],
            ['name' => 'Repairs', 'code' => 'REP'],
            ['name' => 'Maintenance', 'code' => 'MAINT'],
            ['name' => 'Security', 'code' => 'SEC'],
            ['name' => 'Advertising', 'code' => 'ADV'],
            ['name' => 'Marketing', 'code' => 'MKT'],
            ['name' => 'Bank Charges', 'code' => 'BANK'],
            ['name' => 'Government Fees', 'code' => 'GOV'],
            ['name' => 'Taxes', 'code' => 'TAX'],
            ['name' => 'Insurance', 'code' => 'INS'],
            ['name' => 'Professional Services', 'code' => 'PROF'],
            ['name' => 'Other', 'code' => 'OTH'],
        ];

        $companies = Company::all();

        foreach ($companies as $company) {
            Session::put('current_company_id', $company->id);

            foreach ($defaultCategories as $cat) {
                ExpenseCategory::updateOrCreate(
                    [
                        'company_id' => $company->id,
                        'name' => $cat['name'],
                    ],
                    [
                        'code' => $cat['code'],
                        'status' => 'active',
                    ]
                );
            }
        }

        Session::forget('current_company_id');
    }
}
