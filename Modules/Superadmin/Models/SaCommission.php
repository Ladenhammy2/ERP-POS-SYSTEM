<?php

namespace Modules\Superadmin\Models;

use Illuminate\Database\Eloquent\Model;

class SaCommission extends Model
{
    protected $table = 'sa_commissions';

    protected $fillable = ['affiliate_id', 'payment_id', 'amount', 'status', 'paid_at'];

    protected $casts = [
        'amount' => 'decimal:4',
        'paid_at' => 'datetime',
    ];

    public function affiliate()
    {
        return $this->belongsTo(SaAffiliate::class, 'affiliate_id');
    }

    public function payment()
    {
        return $this->belongsTo(SaPayment::class, 'payment_id');
    }
}
