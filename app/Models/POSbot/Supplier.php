<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\POSbot\PurchaseOrder;

class Supplier extends Model
{
    use HasFactory, BelongsToCompany, SoftDeletes;

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'code',
        'type',
        'contact_person',
        'email',
        'phone',
        'alt_phone',
        'website',
        'tax_number',
        'registration_number',
        'address',
        'city',
        'state',
        'postal_code',
        'country',
        'opening_balance',
        'bank_name',
        'bank_account',
        'lead_time_days',
        'payment_terms',
        'notes',
        'is_active',
        'notification_opt_out',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'notification_opt_out' => 'boolean',
        'opening_balance' => 'decimal:2',
        'lead_time_days' => 'integer',
        // Supplier payout details get the same at-rest protection as
        // employee bank fields — supplier bank-change fraud starts with
        // whoever can read the stored number.
        'bank_account' => 'encrypted',
    ];

    public function purchaseOrders()
    {
        return $this->hasMany(PurchaseOrder::class, 'supplier_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
