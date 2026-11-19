<?php

namespace Modules\LoyaltyPromotions\Models;

use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class LpPromotion extends Model
{
    use HasFactory, BelongsToCompany, SoftDeletes;

    protected $table = 'lp_promotions';

    protected $fillable = [
        'company_id',
        'name',
        'type',
        'status',
        'starts_at',
        'ends_at',
        'schedule_json',
        'scope_json',
        'priority',
        'stack_group',
        'exclusive',
        'requires_code',
        'min_tier_id',
        'max_redemptions',
        'redemptions_count',
        'max_per_customer',
        'conditions_json',
        'effects_json',
        'version',
        'created_by',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'schedule_json' => 'array',
        'scope_json' => 'array',
        'priority' => 'integer',
        'exclusive' => 'boolean',
        'requires_code' => 'boolean',
        'max_redemptions' => 'integer',
        'redemptions_count' => 'integer',
        'max_per_customer' => 'integer',
        'conditions_json' => 'array',
        'effects_json' => 'array',
        'version' => 'integer',
    ];

    public function codes()
    {
        return $this->hasMany(LpPromoCode::class, 'promotion_id');
    }

    public function minTier()
    {
        return $this->belongsTo(LpLoyaltyTier::class, 'min_tier_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
