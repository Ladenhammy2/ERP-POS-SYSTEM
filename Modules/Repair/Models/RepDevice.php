<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use App\Models\POSbot\Customer;
use Illuminate\Database\Eloquent\Model;

class RepDevice extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_devices';

    protected $fillable = [
        'company_id', 'customer_id', 'brand_id', 'model_id', 'serial_imei', 'notes',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function brand()
    {
        return $this->belongsTo(RepBrand::class, 'brand_id');
    }

    public function model()
    {
        return $this->belongsTo(RepDeviceModel::class, 'model_id');
    }

    public function jobSheets()
    {
        return $this->hasMany(RepJobSheet::class, 'device_id');
    }
}
