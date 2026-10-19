<?php

namespace Modules\Crm\Models;

use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CrmCampaign extends Model
{
    use BelongsToCompany;

    protected $table = 'crm_campaigns';

    protected $fillable = [
        'company_id', 'name', 'campaign_type', 'target_type', 'target_filter',
        'subject', 'message_body', 'status', 'scheduled_at', 'created_by',
        'client_request_id',
    ];

    protected $casts = [
        'target_filter' => 'array',
        'scheduled_at' => 'datetime',
    ];

    public function logs()
    {
        return $this->hasMany(CrmCampaignLog::class, 'campaign_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
