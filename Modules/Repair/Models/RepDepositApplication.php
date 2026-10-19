<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class RepDepositApplication extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_deposit_applications';

    protected $fillable = [
        'company_id', 'deposit_id', 'sale_id', 'sale_payment_id', 'amount', 'reversed_at', 'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'reversed_at' => 'datetime',
    ];

    public function deposit()
    {
        return $this->belongsTo(RepDeposit::class, 'deposit_id');
    }
}
