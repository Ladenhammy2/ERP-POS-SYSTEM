<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;

class CompanyUserSeeder extends Seeder
{
    public function run(): void
    {
        // Resolve durably — the seeded tenant may be renamed in
        // production. legal_name/email catch that; the oldest row is the
        // last resort so reseeding never creates a duplicate tenant and
        // never rewrites fields the operator already edited.
        $company = Company::where('name', 'SEHACORE LIMITED')
            ->orWhere('legal_name', 'SEHACORE LIMITED')
            ->orWhere('email', 'sehacoresupport@gmail.com')
            ->first()
            ?? Company::orderBy('id')->first();

        if (! $company) {
            $company = Company::create([
                'name' => 'SEHACORE LIMITED',
                'legal_name' => 'SEHACORE LIMITED',
                'email' => 'sehacoresupport@gmail.com',
                'is_active' => true,
                'default_currency_code' => 'USD',
                'default_retail_profit_percent' => 50,
                'default_wholesale_profit_percent' => 45,
            ]);
        }

        foreach (['admin@pay.com', 'superadmin@pay.com'] as $email) {
            $user = User::where('email', $email)->first();
            if ($user && ! $user->companies()->where('company_id', $company->id)->exists()) {
                $user->companies()->attach($company->id);
            }
        }
    }
}
