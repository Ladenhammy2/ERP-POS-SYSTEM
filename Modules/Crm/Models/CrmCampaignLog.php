<?php

namespace Modules\Crm\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class CrmCampaignLog extends Model
{
    use BelongsToCompany;

    protected $table = 'crm_campaign_logs';

    protected $fillable = [
        'company_id', 'campaign_id', 'contact_id', 'recipient_address',
        'delivery_status', 'error_message', 'sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function campaign()
    {
        return $this->belongsTo(CrmCampaign::class, 'campaign_id');
    }

    public function contact()
    {
        return $this->belongsTo(CrmContact::class, 'contact_id');
    }
}
