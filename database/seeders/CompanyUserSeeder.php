<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;

class CompanyUserSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::updateOrCreate(
            ['name' => 'SEHACORE LIMITED'],
            [
                'legal_name' => 'SEHACORE LIMITED',
                'email' => 'sehacoresupport@gmail.com',
                'is_active' => true,
                'default_currency_code' => 'USD',
                'default_retail_profit_percent' => 50,
                'default_wholesale_profit_percent' => 45,
            ]
        );

        $admin = User::where('email', 'admin@pay.com')->first();
        if ($admin && !$admin->companies()->where('company_id', $company->id)->exists()) {
            $admin->companies()->attach($company->id);
        }
    }
}
