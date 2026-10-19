<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\User;

class CustomerCreditTransaction extends Model
{
    use BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'customer_credit_transactions';

    protected $fillable = [
        'company_id',
        'branch_id',
        'customer_id',
        'type',
        'amount',
        'balance_after',
        'source_type',
        'source_id',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'balance_after' => 'decimal:4',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
