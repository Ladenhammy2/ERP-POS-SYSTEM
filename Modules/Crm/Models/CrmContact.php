<?php

namespace Modules\Crm\Models;

use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CrmContact extends Model
{
    use BelongsToCompany;

    protected $table = 'crm_leads_and_customers';

    protected $fillable = [
        'company_id', 'branch_id', 'type', 'contact_status',
        'prefix', 'first_name', 'last_name', 'company_name',
        'email', 'mobile', 'alternate_number', 'tax_number',
        'source_id', 'life_stage_id', 'assigned_to',
        'address_line_1', 'address_line_2', 'city', 'state', 'country', 'zip_code',
        'custom_field1', 'custom_field2', 'custom_field3', 'custom_field4',
        'marketing_opt_in', 'unsubscribed_at', 'unsubscribe_token',
        'converted_at', 'customer_id', 'supplier_id', 'created_by',
        'anonymized_at', 'pii_hash', 'client_request_id',
    ];

    protected $casts = [
        'converted_at' => 'datetime',
        'unsubscribed_at' => 'datetime',
        'anonymized_at' => 'datetime',
        'marketing_opt_in' => 'boolean',
    ];

    /**
     * Every contact gets an unsubscribe token at birth — campaign senders
     * rely on it never being null to build the opt-out link.
     */
    protected static function booted(): void
    {
        static::creating(function (CrmContact $contact) {
            $contact->unsubscribe_token ??= Str::random(48);
        });
    }

    /**
     * Public opt-out URL carried by every campaign message. Token is a
     * single-purpose bearer secret — it can only unsubscribe.
     */
    public function unsubscribeUrl(): ?string
    {
        if (! $this->unsubscribe_token) {
            $this->forceFill(['unsubscribe_token' => Str::random(48)])->save();
        }

        return url('/crm/unsubscribe/'.$this->unsubscribe_token);
    }

    /**
     * Audience rule for marketing campaigns: opted in AND not unsubscribed.
     */
    public function scopeMarketable($query): void
    {
        $query->where('marketing_opt_in', true)->whereNull('unsubscribed_at');
    }

    public function getDisplayNameAttribute(): string
    {
        $name = trim(($this->prefix ? $this->prefix.' ' : '').($this->first_name ?? '').' '.($this->last_name ?? ''));

        return $name !== '' ? $name : ($this->company_name ?? '');
    }

    public function source()
    {
        return $this->belongsTo(CrmSource::class, 'source_id');
    }

    public function lifeStage()
    {
        return $this->belongsTo(CrmLifeStage::class, 'life_stage_id');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function followups()
    {
        return $this->hasMany(CrmFollowup::class, 'contact_id');
    }

    public function proposals()
    {
        return $this->hasMany(CrmProposal::class, 'contact_id');
    }

    public function portalLogin()
    {
        return $this->hasOne(CrmContactLogin::class, 'contact_id');
    }
}
