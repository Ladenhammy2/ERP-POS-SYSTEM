<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\POSbot\Sale;

class Customer extends Model
{
    use HasFactory, BelongsToCompany, SoftDeletes;

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'code',
        'type',
        'email',
        'phone',
        'alt_phone',
        'tax_number',
        'registration_number',
        'address',
        'city',
        'state',
        'postal_code',
        'country',
        'opening_balance',
        'credit_balance',
        'credit_limit',
        'payment_terms',
        'notes',
        'is_active',
        'notification_opt_out',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'notification_opt_out' => 'boolean',
        'opening_balance' => 'decimal:2',
        'credit_balance' => 'decimal:4',
        'credit_limit' => 'decimal:2',
    ];

    public function sales()
    {
        return $this->hasMany(Sale::class, 'customer_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
