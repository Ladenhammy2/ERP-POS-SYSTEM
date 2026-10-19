<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class RepDeposit extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_deposits';

    /** Deposits are branch-owned money — never shared company-level rows. */
    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $fillable = [
        'company_id', 'branch_id', 'client_request_id', 'job_sheet_id', 'deposit_no',
        'amount', 'applied_amount', 'refunded_amount', 'payment_method', 'payment_account_id',
        'reference_no', 'notes', 'register_id', 'register_movement_id', 'received_by',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'applied_amount' => 'decimal:4',
        'refunded_amount' => 'decimal:4',
    ];

    protected $appends = ['balance'];

    /** Money still held for the customer. */
    public function getBalanceAttribute(): float
    {
        return round((float) $this->amount - (float) $this->applied_amount - (float) $this->refunded_amount, 4);
    }

    public function jobSheet()
    {
        return $this->belongsTo(RepJobSheet::class, 'job_sheet_id');
    }

    public function applications()
    {
        return $this->hasMany(RepDepositApplication::class, 'deposit_id');
    }

    public function refunds()
    {
        return $this->hasMany(RepDepositRefund::class, 'deposit_id');
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
