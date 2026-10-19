<?php

namespace Database\Seeders;

use App\Models\HRMbot\DocumentType;
use App\Models\Company;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Session;

class DocumentTypeSeeder extends Seeder
{
    public function run(): void
    {
        $companies = Company::all();

        $defaultTypes = [
            ['name' => 'National ID', 'category' => 'identity', 'is_required' => true, 'requires_expiry' => false, 'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png']],
            ['name' => 'Passport', 'category' => 'identity', 'is_required' => false, 'requires_expiry' => true, 'expiry_warning_days' => 90, 'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png']],
            ['name' => "Driver's License", 'category' => 'identity', 'is_required' => false, 'requires_expiry' => true, 'expiry_warning_days' => 60, 'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png']],
            ['name' => 'Employment Contract', 'category' => 'employment', 'is_required' => true, 'requires_expiry' => false, 'allowed_extensions' => ['pdf', 'docx']],
            ['name' => 'Offer Letter', 'category' => 'employment', 'is_required' => false, 'requires_expiry' => false, 'allowed_extensions' => ['pdf', 'docx']],
            ['name' => 'Degree Certificate', 'category' => 'education', 'is_required' => false, 'requires_expiry' => false, 'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png']],
            ['name' => 'Transcript', 'category' => 'education', 'is_required' => false, 'requires_expiry' => false, 'allowed_extensions' => ['pdf']],
            ['name' => 'Tax Certificate', 'category' => 'tax', 'is_required' => true, 'requires_expiry' => true, 'expiry_warning_days' => 30, 'allowed_extensions' => ['pdf']],
            ['name' => 'Bank Account Document', 'category' => 'payroll', 'is_required' => true, 'requires_expiry' => false, 'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png']],
            ['name' => 'Work Permit', 'category' => 'compliance', 'is_required' => false, 'requires_expiry' => true, 'expiry_warning_days' => 90, 'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png']],
            ['name' => 'Visa', 'category' => 'compliance', 'is_required' => false, 'requires_expiry' => true, 'expiry_warning_days' => 90, 'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png']],
            ['name' => 'Medical Certificate', 'category' => 'medical', 'is_required' => false, 'requires_expiry' => true, 'expiry_warning_days' => 30, 'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png']],
            ['name' => 'Training Certificate', 'category' => 'training', 'is_required' => false, 'requires_expiry' => false, 'allow_multiple' => true, 'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png']],
            ['name' => 'Other Supporting Document', 'category' => 'other', 'is_required' => false, 'requires_expiry' => false, 'allow_multiple' => true, 'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png', 'docx']],
        ];

        foreach ($companies as $company) {
            Session::put('current_company_id', $company->id);
            foreach ($defaultTypes as $type) {
                DocumentType::updateOrCreate(
                    ['company_id' => $company->id, 'name' => $type['name']],
                    array_merge($type, [
                        'max_file_size_kb' => 5120,
                        'requires_approval' => true,
                        'allow_replacement' => true,
                        'is_active' => true,
                    ])
                );
            }
        }
        Session::forget('current_company_id');
    }
}
