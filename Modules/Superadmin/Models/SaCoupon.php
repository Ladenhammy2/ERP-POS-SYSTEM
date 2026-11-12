<?php

namespace Modules\Superadmin\Models;

use Illuminate\Database\Eloquent\Model;

class SaCoupon extends Model
{
    protected $table = 'sa_coupons';

    protected $fillable = [
        'code', 'discount_type', 'amount', 'max_uses', 'used_count',
        'expires_at', 'is_active',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'expires_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function isUsable(): bool
    {
        if (! $this->is_active) {
            return false;
        }
        if ($this->expires_at && $this->expires_at->isPast()) {
            return false;
        }
        if ($this->max_uses !== null && $this->used_count >= $this->max_uses) {
            return false;
        }

        return true;
    }

    public function redemptions()
    {
        return $this->hasMany(SaCouponRedemption::class, 'coupon_id');
    }

    /** Discount for a given gross price. */
    public function discountFor(float $price): float
    {
        $discount = $this->discount_type === 'percent'
            ? $price * ((float) $this->amount / 100)
            : (float) $this->amount;

        return min(max($discount, 0), $price);
    }
}
