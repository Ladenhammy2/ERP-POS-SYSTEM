<?php

namespace Modules\LoyaltyPromotions\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LpLoyaltyTier extends Model
{
    use HasFactory, BelongsToCompany;

    protected $table = 'lp_loyalty_tiers';

    protected $fillable = [
        'company_id',
        'name',
        'threshold',
        'earn_multiplier',
        'color',
        'priority',
    ];

    protected $casts = [
        'threshold' => 'decimal:2',
        'earn_multiplier' => 'decimal:2',
        'priority' => 'integer',
    ];

    public function accounts()
    {
        return $this->hasMany(LpLoyaltyAccount::class, 'tier_id');
    }
}
