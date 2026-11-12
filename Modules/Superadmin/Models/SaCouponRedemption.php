<?php

namespace Modules\Superadmin\Models;

use App\Models\Company;
use Illuminate\Database\Eloquent\Model;

/**
 * SA-08 — one row per (coupon, company) live redemption. Created
 * atomically with the used_count increment; deleted when the pending
 * checkout holding it is rejected or superseded.
 */
class SaCouponRedemption extends Model
{
    protected $table = 'sa_coupon_redemptions';

    protected $fillable = ['coupon_id', 'company_id', 'subscription_id'];

    public function coupon()
    {
        return $this->belongsTo(SaCoupon::class, 'coupon_id');
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function subscription()
    {
        return $this->belongsTo(SaSubscription::class, 'subscription_id');
    }
}
