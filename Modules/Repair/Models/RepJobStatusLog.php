<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class RepJobStatusLog extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_job_status_logs';

    public $timestamps = true;

    const UPDATED_AT = null;

    protected $fillable = [
        'company_id', 'job_sheet_id', 'from_status_id', 'to_status_id',
        'changed_by', 'note',
    ];

    public function jobSheet()
    {
        return $this->belongsTo(RepJobSheet::class, 'job_sheet_id');
    }

    public function fromStatus()
    {
        return $this->belongsTo(RepStatus::class, 'from_status_id');
    }

    public function toStatus()
    {
        return $this->belongsTo(RepStatus::class, 'to_status_id');
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
