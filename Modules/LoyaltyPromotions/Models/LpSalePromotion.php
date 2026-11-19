<?php

namespace Modules\LoyaltyPromotions\Models;

use App\Models\BelongsToCompany;
use App\Models\POSbot\Sale;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LpSalePromotion extends Model
{
    use HasFactory, BelongsToCompany;

    public $timestamps = false;

    protected $table = 'lp_sale_promotions';

    protected $fillable = [
        'company_id',
        'sale_id',
        'promotion_id',
        'promo_code_id',
        'code',
        'amount',
        'label',
        'created_at',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'created_at' => 'datetime',
    ];

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function promotion()
    {
        return $this->belongsTo(LpPromotion::class, 'promotion_id');
    }

    public function promoCode()
    {
        return $this->belongsTo(LpPromoCode::class, 'promo_code_id');
    }
}
