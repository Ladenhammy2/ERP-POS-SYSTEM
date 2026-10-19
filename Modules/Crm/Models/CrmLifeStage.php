<?php

namespace Modules\Crm\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class CrmLifeStage extends Model
{
    use BelongsToCompany;

    protected $table = 'crm_life_stages';

    protected $fillable = [
        'company_id', 'name', 'display_order', 'is_default',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'display_order' => 'integer',
    ];

    public function contacts()
    {
        return $this->hasMany(CrmContact::class, 'life_stage_id');
    }
}
