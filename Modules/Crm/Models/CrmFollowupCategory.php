<?php

namespace Modules\Crm\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class CrmFollowupCategory extends Model
{
    use BelongsToCompany;

    protected $table = 'crm_followup_categories';

    protected $fillable = [
        'company_id', 'name', 'color_code',
    ];

    public function followups()
    {
        return $this->hasMany(CrmFollowup::class, 'category_id');
    }
}
