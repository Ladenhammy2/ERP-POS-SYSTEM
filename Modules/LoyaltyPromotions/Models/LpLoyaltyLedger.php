<?php

namespace Modules\LoyaltyPromotions\Models;

use App\Models\BelongsToCompany;
use App\Models\POSbot\Sale;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LpLoyaltyLedger extends Model
{
    use HasFactory, BelongsToCompany;

    public $timestamps = false;

    protected $table = 'lp_loyalty_ledger';

    protected $fillable = [
        'company_id',
        'account_id',
        'delta',
        'reason',
        'order_id',
        'device_id',
        'idempotency_key',
        'expires_at',
        'remaining',
        'notes',
        'created_by',
        'created_at',
    ];

    protected $casts = [
        'delta' => 'integer',
        'remaining' => 'integer',
        'expires_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function account()
    {
        return $this->belongsTo(LpLoyaltyAccount::class, 'account_id');
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'order_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
