<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class RepChecklist extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_checklists';

    protected $fillable = [
        'company_id', 'name', 'brand_id', 'items', 'is_active',
    ];

    protected $casts = [
        'items' => 'array',
        'is_active' => 'boolean',
    ];

    public function brand()
    {
        return $this->belongsTo(RepBrand::class, 'brand_id');
    }
}
