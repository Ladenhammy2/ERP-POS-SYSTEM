<?php

namespace Modules\LoyaltyPromotions\Models;

use App\Models\BelongsToCompany;
use App\Models\POSbot\SaleItem;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LpSaleItemDiscount extends Model
{
    use HasFactory, BelongsToCompany;

    public $timestamps = false;

    protected $table = 'lp_sale_item_discounts';

    protected $fillable = [
        'company_id',
        'sale_item_id',
        'promotion_id',
        'amount',
        'type',
        'created_at',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'created_at' => 'datetime',
    ];

    public function saleItem()
    {
        return $this->belongsTo(SaleItem::class, 'sale_item_id');
    }

    public function promotion()
    {
        return $this->belongsTo(LpPromotion::class, 'promotion_id');
    }
}
