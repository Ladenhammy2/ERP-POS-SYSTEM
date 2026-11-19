<?php

namespace App\Models\HRMbot;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Saved-address book row — one employee's reusable delivery location.
 * Informal addresses fail deliveries; landmarks/contact live here once.
 */
class DeliveryAddress extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'employee_id', 'label', 'location',
        'landmark', 'contact_name', 'contact_phone',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
