<?php

namespace App\Models\HRMbot;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DocumentType extends Model
{
    use HasFactory, BelongsToCompany;

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'category',
        'description',
        'is_required',
        'applicable_employment_types',
        'allowed_extensions',
        'max_file_size_kb',
        'requires_expiry',
        'expiry_warning_days',
        'requires_approval',
        'allow_replacement',
        'allow_multiple',
        'retention_years',
        'is_active',
    ];

    protected $casts = [
        'is_required' => 'boolean',
        'applicable_employment_types' => 'array',
        'allowed_extensions' => 'array',
        'max_file_size_kb' => 'integer',
        'requires_expiry' => 'boolean',
        'expiry_warning_days' => 'integer',
        'requires_approval' => 'boolean',
        'allow_replacement' => 'boolean',
        'allow_multiple' => 'boolean',
        'retention_years' => 'integer',
        'is_active' => 'boolean',
    ];

    public function employeeDocuments(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }
}
