<?php

namespace Modules\Superadmin\Models;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class SaCompanyMeta extends Model
{
    protected $table = 'sa_company_meta';

    protected $fillable = ['company_id', 'owner_user_id', 'registration_data'];

    protected $casts = [
        'registration_data' => 'array',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }
}
