<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class RepDeviceModel extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_device_models';

    protected $fillable = [
        'company_id', 'brand_id', 'name', 'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function brand()
    {
        return $this->belongsTo(RepBrand::class, 'brand_id');
    }

    public function jobSheets()
    {
        return $this->hasMany(RepJobSheet::class, 'model_id');
    }
}
