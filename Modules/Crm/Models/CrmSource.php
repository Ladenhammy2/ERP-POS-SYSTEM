<?php

namespace Modules\Crm\Models;

use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CrmSource extends Model
{
    use BelongsToCompany;

    protected $table = 'crm_sources';

    protected $fillable = [
        'company_id', 'name', 'description', 'created_by',
    ];

    public function contacts()
    {
        return $this->hasMany(CrmContact::class, 'source_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
