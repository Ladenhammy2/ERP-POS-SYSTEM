<?php

namespace Modules\LoyaltyPromotions\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LpLoyaltyProgram extends Model
{
    use HasFactory, BelongsToCompany;

    protected $table = 'lp_loyalty_programs';

    protected $fillable = [
        'company_id',
        'is_active',
        'program_name',
        'earn_rate',
        'point_value',
        'min_points_to_redeem',
        'max_points_per_order',
        'max_discount_percentage',
        'offline_max_points',
        'expiry_months',
        'rounding_rule',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'earn_rate' => 'decimal:4',
        'point_value' => 'decimal:4',
        'min_points_to_redeem' => 'integer',
        'max_points_per_order' => 'integer',
        'max_discount_percentage' => 'decimal:2',
        'offline_max_points' => 'integer',
        'expiry_months' => 'integer',
    ];

    public static function forCurrentCompany(): ?self
    {
        return static::first();
    }
}
