<?php

namespace Modules\Superadmin\Models;

use App\Models\Company;
use Illuminate\Database\Eloquent\Model;

class SaReferral extends Model
{
    protected $table = 'sa_referrals';

    protected $fillable = ['affiliate_id', 'company_id'];

    public function affiliate()
    {
        return $this->belongsTo(SaAffiliate::class, 'affiliate_id');
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}
