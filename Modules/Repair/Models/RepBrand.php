<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class RepBrand extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_brands';

    protected $fillable = [
        'company_id', 'branch_id', 'name', 'category', 'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function models()
    {
        return $this->hasMany(RepDeviceModel::class, 'brand_id');
    }
}
