<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\HRMbot\Employee;
use App\Models\User;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Session;

class Delivery extends Model
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'employee_id',
        'delivery_number',
        'title',
        'description',
        'pickup_location',
        'pickup_contact_name',
        'pickup_contact_phone',
        'pickup_landmark',
        'delivery_location',
        'delivery_contact_name',
        'delivery_contact_phone',
        'delivery_landmark',
        'priority',
        'status',
        'requested_date',
        'dispatched_at',
        'delivered_at',
        'completed_at',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'cancellation_reason',
        'invoice_number',
        'invoice_total',
        'requested_by',
        'signature',
        'received_by',
        'seal_number',
        'contact_confirmed_at',
        'contact_confirmed_by',
        'cost',
        'cost_currency',
        'notes',
        'client_request_id',
    ];

    protected $casts = [
        'requested_date' => 'date:Y-m-d',
        'dispatched_at' => 'datetime',
        'delivered_at' => 'datetime',
        'completed_at' => 'datetime',
        'approved_at' => 'datetime',
        'contact_confirmed_at' => 'datetime',
        'cost' => 'decimal:4',
        'invoice_total' => 'decimal:4',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (!$model->delivery_number) {
                $year = now()->year;
                $companyId = $model->company_id;
                $next = NumberSequence::nextForColumn(
                    "hrmbot.delivery:{$companyId}:{$year}",
                    (new static)->getTable(),
                    'delivery_number',
                    "DLV-{$year}-",
                    ['company_id' => $companyId]
                );
                $model->delivery_number = 'DLV-' . $year . '-' . str_pad($next, 4, '0', STR_PAD_LEFT);
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function trackings(): HasMany
    {
        return $this->hasMany(DeliveryTracking::class)->orderBy('changed_at');
    }
}
