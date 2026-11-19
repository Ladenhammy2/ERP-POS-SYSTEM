<?php

namespace Modules\LoyaltyPromotions\Models;

use App\Models\BelongsToCompany;
use App\Models\POSbot\Customer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LpLoyaltyAccount extends Model
{
    use HasFactory, BelongsToCompany;

    protected $table = 'lp_loyalty_accounts';

    protected $fillable = [
        'company_id',
        'customer_id',
        'tier_id',
        'current_balance',
        'lifetime_points',
        'lifetime_spent',
        'last_activity_at',
    ];

    protected $casts = [
        'current_balance' => 'integer',
        'lifetime_points' => 'integer',
        'lifetime_spent' => 'decimal:2',
        'last_activity_at' => 'datetime',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function tier()
    {
        return $this->belongsTo(LpLoyaltyTier::class, 'tier_id');
    }

    public function ledger()
    {
        return $this->hasMany(LpLoyaltyLedger::class, 'account_id')->latest('created_at');
    }

    public static function getOrCreateForCustomer(int $customerId, int $companyId): self
    {
        return static::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $companyId, 'customer_id' => $customerId],
            ['current_balance' => 0, 'lifetime_points' => 0, 'lifetime_spent' => 0]
        );
    }
}
