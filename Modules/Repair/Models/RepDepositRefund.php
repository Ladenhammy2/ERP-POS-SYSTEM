<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class RepDepositRefund extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_deposit_refunds';

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $fillable = [
        'company_id', 'branch_id', 'client_request_id', 'deposit_id', 'amount', 'payment_method',
        'payment_account_id', 'register_id', 'register_movement_id', 'reason', 'refunded_by',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
    ];

    public function deposit()
    {
        return $this->belongsTo(RepDeposit::class, 'deposit_id');
    }

    public function refunder()
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }
}
