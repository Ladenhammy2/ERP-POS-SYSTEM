<?php

namespace Modules\Superadmin\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class SaAffiliate extends Model
{
    protected $table = 'sa_affiliates';

    protected $fillable = ['user_id', 'code', 'commission_rate', 'is_active'];

    protected $casts = [
        'commission_rate' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function referrals()
    {
        return $this->hasMany(SaReferral::class, 'affiliate_id');
    }

    public function commissions()
    {
        return $this->hasMany(SaCommission::class, 'affiliate_id');
    }
}
