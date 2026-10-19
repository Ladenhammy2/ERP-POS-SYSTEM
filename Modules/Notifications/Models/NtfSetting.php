<?php

namespace Modules\Notifications\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class NtfSetting extends Model
{
    use BelongsToCompany;

    protected $table = 'ntf_settings';

    protected $fillable = [
        'company_id',
        'email_mode', 'email_from_name', 'email_from_address', 'smtp_config',
        'sms_config', 'whatsapp_config',
        'internal_recipient_ids', 'low_stock_schedule', 'daily_summary_time',
        'low_stock_state',
        'expiry_alert_schedule', 'expiry_alert_days', 'expiry_alert_state',
    ];

    protected $casts = [
        // Credentials are encrypted at rest — a DB dump or backup must
        // not hand an attacker live SMS/SMTP/WhatsApp keys.
        'smtp_config' => \Modules\Notifications\Casts\EncryptedJson::class,
        'sms_config' => \Modules\Notifications\Casts\EncryptedJson::class,
        'whatsapp_config' => \Modules\Notifications\Casts\EncryptedJson::class,
        'internal_recipient_ids' => 'array',
        'low_stock_state' => 'array',
        'expiry_alert_state' => 'array',
        'expiry_alert_days' => 'integer',
    ];

    public static function forCompany(int $companyId): self
    {
        return static::withoutGlobalScopes()->firstOrCreate(['company_id' => $companyId]);
    }

    /**
     * Secrets never leave the server — mask credential fields in API
     * output, recursively. Top-level keys weren't enough: gateway auth
     * also lives in sms_config.headers.Authorization and similar nests.
     */
    public function masked(): array
    {
        $attrs = $this->toArray();
        foreach (['smtp_config', 'sms_config', 'whatsapp_config'] as $cfgKey) {
            $attrs[$cfgKey] = self::maskSecrets($attrs[$cfgKey] ?? []);
        }

        return $attrs;
    }

    private static function maskSecrets(array $cfg): array
    {
        foreach ($cfg as $k => $v) {
            if (is_array($v)) {
                $cfg[$k] = self::maskSecrets($v);
            } elseif (is_string($v) && $v !== ''
                && preg_match('/key|token|secret|password|auth|credential/i', (string) $k)) {
                $cfg[$k] = str_repeat('•', 8);
            }
        }

        return $cfg;
    }
}
