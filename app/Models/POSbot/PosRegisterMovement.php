<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Models\User;

class PosRegisterMovement extends Model
{
    use BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'pos_register_movements';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'register_id',
        'payment_account_id',
        'contra_account_id',
        'type',
        'amount',
        'reason',
        'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
    ];

    public function register()
    {
        return $this->belongsTo(PosRegister::class, 'register_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function paymentAccount()
    {
        return $this->belongsTo(\Modules\Accounting\Models\Account::class, 'payment_account_id');
    }

    public function contraAccount()
    {
        return $this->belongsTo(\Modules\Accounting\Models\Account::class, 'contra_account_id');
    }
}
