<?php

namespace Modules\Assets\Models;

use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class Asset extends Model
{
    use BelongsToCompany;

    protected $table = 'ast_assets';

    public const STATUS_UNALLOCATED = 'unallocated';
    public const STATUS_ALLOCATED = 'allocated';
    public const STATUS_MAINTENANCE = 'maintenance';

    protected $fillable = [
        'company_id', 'branch_id', 'asset_code', 'name', 'category_id',
        'quantity', 'purchase_date', 'purchase_price', 'model', 'serial_number',
        'warranty_expiry_date', 'image', 'description', 'is_allocatable',
        'status', 'created_by',
    ];

    protected $casts = [
        'purchase_date' => 'date:Y-m-d',
        'warranty_expiry_date' => 'date:Y-m-d',
        'purchase_price' => 'decimal:4',
        'quantity' => 'integer',
        'is_allocatable' => 'boolean',
    ];

    // Match DB defaults in-memory — a freshly created model shouldn't
    // need ->refresh() before lifecycle checks read these.
    protected $attributes = [
        'is_allocatable' => true,
        'quantity' => 1,
        'status' => self::STATUS_UNALLOCATED,
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function category()
    {
        return $this->belongsTo(AssetCategory::class, 'category_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function allocations()
    {
        return $this->hasMany(AssetAllocation::class, 'asset_id');
    }

    public function activeAllocations()
    {
        return $this->hasMany(AssetAllocation::class, 'asset_id')->where('status', 'active');
    }

    public function maintenances()
    {
        return $this->hasMany(AssetMaintenance::class, 'asset_id');
    }

    /**
     * Quantity still available for allocation — total minus actively
     * allocated units. Maintenance does not consume allocation quantity;
     * the whole asset is locked while under maintenance.
     */
    public function availableQuantity(): int
    {
        return max(0, $this->quantity - (int) $this->activeAllocations()->sum('allocated_qty'));
    }
}
