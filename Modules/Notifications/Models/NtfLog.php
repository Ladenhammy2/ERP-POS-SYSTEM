<?php

namespace Modules\Notifications\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class NtfLog extends Model
{
    use BelongsToCompany;

    /**
     * Log rows carry recipient PII and message bodies. The delivery-log
     * index additionally restricts branch-only users to their own
     * branches' rows; this default keeps shared (company-level) rows
     * visible where global scope alone is used (e.g. resend binding).
     */
    protected static function branchScopeIncludesSharedRows(): bool
    {
        return true;
    }

    protected $table = 'ntf_logs';

    protected $fillable = [
        'company_id', 'branch_id', 'channel', 'template_for',
        'recipient_address', 'recipient_name', 'subject', 'message_body',
        'payload', 'status', 'error_message', 'notifiable_type', 'notifiable_id', 'created_by',
        'resend_count',
    ];

    protected $casts = [
        'payload' => 'array',
    ];

    public function notifiable()
    {
        return $this->morphTo();
    }
}
