<?php

namespace Modules\Crm\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class CrmSetting extends Model
{
    use BelongsToCompany;

    protected $table = 'crm_settings';

    protected $fillable = [
        'company_id', 'default_lead_source_id', 'default_life_stage_id',
        'auto_assign_leads', 'assignment_mode',
        'email_gateway_config', 'sms_gateway_config', 'contact_retention_days',
    ];

    protected $casts = [
        'auto_assign_leads' => 'boolean',
        'email_gateway_config' => 'array',
        'sms_gateway_config' => 'array',
    ];

    public static function forCompany(int $companyId): self
    {
        return static::withoutGlobalScopes()->firstOrCreate(['company_id' => $companyId]);
    }
}
