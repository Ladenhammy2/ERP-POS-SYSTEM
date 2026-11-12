<?php

namespace Modules\Superadmin\Models;

use App\Models\Company;
use Illuminate\Database\Eloquent\Model;

class SaSubscription extends Model
{
    protected $table = 'sa_subscriptions';

    public const STATUS_TRIAL = 'trial';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PENDING = 'pending';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'company_id', 'package_id', 'status', 'starts_at', 'ends_at',
        'trial_ends_at', 'coupon_id', 'discount_amount', 'price_paid',
        'expiry_notice_stage',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'trial_ends_at' => 'datetime',
        'discount_amount' => 'decimal:4',
        'price_paid' => 'decimal:4',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function package()
    {
        return $this->belongsTo(SaPackage::class, 'package_id');
    }

    public function coupon()
    {
        return $this->belongsTo(SaCoupon::class, 'coupon_id');
    }

    public function payments()
    {
        return $this->hasMany(SaPayment::class, 'subscription_id');
    }

    /** Live subscriptions grant access: active, or trial before trial_ends_at. */
    public function isLive(): bool
    {
        if ($this->status === self::STATUS_ACTIVE) {
            return $this->ends_at === null || $this->ends_at->isFuture();
        }

        if ($this->status === self::STATUS_TRIAL) {
            // Fail closed: a trial with no end date is a data anomaly,
            // not a permanent grant — the daily sweep then expires it.
            return $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
        }

        return false;
    }

    /** Past the paid/trial end but still inside the package grace window. */
    public function inGrace(): bool
    {
        $graceDays = (int) ($this->package?->grace_days ?? 0);
        if ($graceDays <= 0) {
            return false;
        }

        $end = $this->status === self::STATUS_TRIAL ? $this->trial_ends_at : $this->ends_at;

        return $end !== null
            && $end->isPast()
            && $end->copy()->addDays($graceDays)->isFuture();
    }

    public function daysUntilExpiry(): ?int
    {
        $end = $this->status === self::STATUS_TRIAL ? $this->trial_ends_at : $this->ends_at;
        if ($end === null) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays($end->startOfDay(), false);
    }
}
