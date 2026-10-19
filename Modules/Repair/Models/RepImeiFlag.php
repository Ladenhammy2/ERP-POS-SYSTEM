<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Company-level IMEI/serial blocklist — stolen devices, fraud returns,
 * devices the business refuses to service. Checked at job intake.
 */
class RepImeiFlag extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_imei_flags';

    protected $fillable = ['company_id', 'serial_imei', 'reason', 'created_by'];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
