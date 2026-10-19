<?php

namespace Modules\Superadmin\Models;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class SaPayment extends Model
{
    protected $table = 'sa_payments';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'subscription_id', 'company_id', 'amount', 'method', 'reference',
        'payer_note', 'proof_path', 'status', 'reviewed_by', 'reviewed_at',
        'review_note',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'reviewed_at' => 'datetime',
    ];

    public function subscription()
    {
        return $this->belongsTo(SaSubscription::class, 'subscription_id');
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
