<?php

namespace Modules\Crm\Models;

use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\POSbot\Sale;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CrmFollowup extends Model
{
    use BelongsToCompany;

    protected $table = 'crm_followups';

    protected $fillable = [
        'company_id', 'branch_id', 'contact_id', 'sale_id', 'category_id',
        'title', 'description', 'start_datetime', 'end_datetime',
        'status', 'type', 'is_recurring', 'recurrence_interval', 'recurrence_type',
        'assigned_to', 'created_by', 'client_request_id',
    ];

    protected $casts = [
        'start_datetime' => 'datetime',
        'end_datetime' => 'datetime',
        'is_recurring' => 'boolean',
        'recurrence_interval' => 'integer',
    ];

    public function contact()
    {
        return $this->belongsTo(CrmContact::class, 'contact_id');
    }

    public function category()
    {
        return $this->belongsTo(CrmFollowupCategory::class, 'category_id');
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
