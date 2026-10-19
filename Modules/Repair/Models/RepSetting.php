<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class RepSetting extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_settings';

    protected $fillable = [
        'company_id',
        'job_sheet_prefix', 'job_sheet_next_no',
        'terms_and_conditions', 'barcode_type', 'paper_size',
        'labor_product_id', 'diagnostic_product_id', 'post_invoice_status_id',
        'notify_subject', 'notify_email_body', 'notify_sms_body', 'notify_whatsapp_body',
        'notify_email_enabled', 'notify_sms_enabled', 'notify_whatsapp_enabled', 'notify_in_app_enabled',
        'deposit_suggest_percent',
        'default_warranty_days', 'data_retention_days',
    ];

    protected $casts = [
        'job_sheet_next_no' => 'integer',
        'deposit_suggest_percent' => 'float',
        'default_warranty_days' => 'integer',
        'data_retention_days' => 'integer',
        'notify_email_enabled' => 'boolean',
        'notify_sms_enabled' => 'boolean',
        'notify_whatsapp_enabled' => 'boolean',
        'notify_in_app_enabled' => 'boolean',
    ];

    /**
     * Per-company singleton — create the row on first access.
     */
    public static function forCompany(?int $companyId = null): self
    {
        $companyId = $companyId ?: \App\Support\BranchScope::companyId();

        return static::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $companyId],
            [
                'job_sheet_prefix' => 'REP',
                'job_sheet_next_no' => 1,
                'barcode_type' => 'qr',
                'paper_size' => 'A4',
                'notify_in_app_enabled' => true,
                'notify_subject' => 'Repair update — {job_sheet_no} is now {status_name}',
                'notify_email_body' => '<p>Dear {contact_name},</p><p>Your device <strong>{device_name}</strong> (job <strong>{job_sheet_no}</strong>) status is now <strong>{status_name}</strong>.</p><p>Expected delivery: {expected_delivery}.</p><p>Regards,<br>{business_name}</p>',
                'notify_sms_body' => 'Dear {contact_name}, your repair {job_sheet_no} is now {status_name}. — {business_name}',
                'notify_whatsapp_body' => 'Dear {contact_name}, your repair {job_sheet_no} is now {status_name}. Expected delivery: {expected_delivery}. — {business_name}',
            ]
        );
    }

    /**
     * Atomic job-sheet number allocation — increments next_no under the row
     * lock inside a transaction so two intakes can never collide.
     */
    public static function allocateJobSheetNo(int $companyId): string
    {
        $settings = static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->lockForUpdate()
            ->first() ?: static::forCompany($companyId);

        $next = (int) $settings->job_sheet_next_no;
        $settings->increment('job_sheet_next_no');

        return sprintf('%s-%s-%04d', $settings->job_sheet_prefix, now()->format('Y'), $next);
    }
}
