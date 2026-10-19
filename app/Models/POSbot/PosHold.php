<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Models\User;
use App\Models\POSbot\Customer;

class PosHold extends Model
{
    use BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'pos_holds';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'hold_reference',
        'customer_id',
        'customer_name',
        'sale_date',
        'price_type',
        'grand_total',
        'item_count',
        'notes',
        'cart_payload',
        'created_by',
    ];

    protected $casts = [
        'sale_date' => 'date:Y-m-d',
        'grand_total' => 'decimal:4',
        'item_count' => 'integer',
        'cart_payload' => 'array',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
