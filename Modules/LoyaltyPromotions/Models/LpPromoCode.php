<?php

namespace Modules\LoyaltyPromotions\Models;

use App\Models\BelongsToCompany;
use App\Models\POSbot\Customer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LpPromoCode extends Model
{
    use HasFactory, BelongsToCompany;

    protected $table = 'lp_promo_codes';

    protected $fillable = [
        'company_id',
        'promotion_id',
        'code',
        'single_use',
        'customer_id',
        'redemptions_count',
        'max_redemptions',
        'expires_at',
        'is_active',
    ];

    protected $casts = [
        'single_use' => 'boolean',
        'redemptions_count' => 'integer',
        'max_redemptions' => 'integer',
        'expires_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function promotion()
    {
        return $this->belongsTo(LpPromotion::class, 'promotion_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
