<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class RepJobSheet extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected $table = 'rep_job_sheets';

    /**
     * Job sheets are branch-owned transactional rows — a branch-restricted
     * user must not see other branches' repairs (no shared NULL rows).
     */
    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $fillable = [
        'company_id', 'branch_id', 'client_request_id', 'job_sheet_no', 'customer_id', 'device_id',
        'brand_id', 'model_id', 'serial_imei', 'serial_imei_hash', 'device_password',
        'condition_notes', 'checklist_id', 'checklist_results',
        'issue_description', 'technician_notes', 'technician_id',
        'status_id', 'expected_delivery_at', 'estimated_charge',
        'warranty_days', 'warranty_until', 'anonymized_at',
        'sale_id', 'created_by',
    ];

    protected $casts = [
        'checklist_results' => 'array',
        'expected_delivery_at' => 'datetime',
        'estimated_charge' => 'decimal:4',
        'warranty_days' => 'integer',
        'warranty_until' => 'date',
        'anonymized_at' => 'datetime',
        // APP_KEY-backed encrypted cast — column stores ciphertext only.
        'device_password' => 'encrypted',
    ];

    protected $hidden = [
        // Never serialize the credential — the API exposes `has_password`
        // and a permission-gated reveal endpoint instead.
        'device_password',
    ];

    protected $appends = ['has_password', 'warranty_active'];

    public function getHasPasswordAttribute(): bool
    {
        return ! empty($this->getRawOriginal('device_password'));
    }

    /** True while the released device is still inside its warranty window. */
    public function getWarrantyActiveAttribute(): bool
    {
        return $this->warranty_until !== null && ! $this->warranty_until->isPast();
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function device()
    {
        return $this->belongsTo(RepDevice::class, 'device_id');
    }

    public function brand()
    {
        return $this->belongsTo(RepBrand::class, 'brand_id');
    }

    public function deviceModel()
    {
        return $this->belongsTo(RepDeviceModel::class, 'model_id');
    }

    public function status()
    {
        return $this->belongsTo(RepStatus::class, 'status_id');
    }

    public function technician()
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function checklist()
    {
        return $this->belongsTo(RepChecklist::class, 'checklist_id');
    }

    public function parts()
    {
        return $this->hasMany(RepJobPart::class, 'job_sheet_id');
    }

    public function deposits()
    {
        return $this->hasMany(RepDeposit::class, 'job_sheet_id')->orderBy('id');
    }

    public function statusLogs()
    {
        return $this->hasMany(RepJobStatusLog::class, 'job_sheet_id')->orderBy('created_at');
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function branch()
    {
        return $this->belongsTo(\App\Models\Branch::class, 'branch_id');
    }
}
