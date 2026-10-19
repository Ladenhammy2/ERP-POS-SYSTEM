<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;

class WarrantyPolicy extends Model
{
    use HasFactory, BelongsToCompany;

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'display_name',
        'type',
        'duration_value',
        'duration_unit',
        'coverage_scope',
        'terms',
        'pricing_type',
        'pricing_value',
        'requires_serial',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'requires_serial' => 'boolean',
        'sort_order' => 'integer',
        'duration_value' => 'integer',
        'coverage_scope' => 'array',
        'pricing_value' => 'decimal:2',
    ];
}
