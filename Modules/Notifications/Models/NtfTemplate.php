<?php

namespace Modules\Notifications\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class NtfTemplate extends Model
{
    use BelongsToCompany;

    protected $table = 'ntf_templates';

    protected $fillable = [
        'company_id', 'template_for', 'label', 'audience',
        'email_subject', 'email_body', 'sms_body', 'whatsapp_body',
        'in_app_title', 'in_app_body',
        'auto_send_email', 'auto_send_sms', 'auto_send_whatsapp', 'auto_send_in_app', 'auto_send_push',
        'is_active',
    ];

    protected $casts = [
        'auto_send_email' => 'boolean',
        'auto_send_sms' => 'boolean',
        'auto_send_whatsapp' => 'boolean',
        'auto_send_in_app' => 'boolean',
        'auto_send_push' => 'boolean',
        'is_active' => 'boolean',
    ];

    public static function forTrigger(int $companyId, string $key): ?self
    {
        return static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('template_for', $key)
            ->first();
    }
}
