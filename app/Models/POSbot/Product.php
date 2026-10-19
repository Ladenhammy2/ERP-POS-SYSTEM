<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\BelongsToCompany;

class Product extends Model
{
    use HasFactory, BelongsToCompany, SoftDeletes;

    protected $fillable = [
        'company_id',
        'name',
        'sku',
        'barcode',
        'barcode_type',
        'type',
        'category_id',
        'brand_id',
        'description',
        'image',
        'cost_price',
        'weighted_average_cost',
        'retail_profit_percent',
        'selling_price',
        'wholesale_profit_percent',
        'wholesale_price',
        'tax_class',
        'tax_inclusive',
        'tax_rate_id',
        'tax_type',
        'wholesale_tiers',
        'track_stock',
        'opening_quantity',
        'reorder_level',
        'reorder_quantity',
        'unit_id',
        'lot_batch_tracking',
        'expiry_tracking',
        'serial_tracking',
        'has_variants',
        'variant_data',
        'modifiers',
        'sellable_pos',
        'sellable_online',
        'fast_key',
        'age_restriction',
        'supplier_id',
        'supplier_product_code',
        'warranty_policy_id',
        'is_active',
    ];

    protected $casts = [
        'cost_price' => 'decimal:4',
        'weighted_average_cost' => 'decimal:4',
        'retail_profit_percent' => 'decimal:4',
        'selling_price' => 'decimal:4',
        'wholesale_profit_percent' => 'decimal:4',
        'wholesale_price' => 'decimal:4',
        'opening_quantity' => 'decimal:4',
        'reorder_level' => 'decimal:4',
        'reorder_quantity' => 'decimal:4',
        'tax_inclusive' => 'boolean',
        'tax_type' => 'string',
        'track_stock' => 'boolean',
        'lot_batch_tracking' => 'boolean',
        'expiry_tracking' => 'boolean',
        'serial_tracking' => 'boolean',
        'has_variants' => 'boolean',
        'sellable_pos' => 'boolean',
        'sellable_online' => 'boolean',
        'fast_key' => 'boolean',
        'is_active' => 'boolean',
        'wholesale_tiers' => 'array',
        'variant_data' => 'array',
        'modifiers' => 'array',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(ProductBrand::class, 'brand_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'unit_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'tax_rate_id');
    }

    public function warrantyPolicy(): BelongsTo
    {
        return $this->belongsTo(WarrantyPolicy::class, 'warranty_policy_id');
    }

    public function masterProductStock(): HasOne
    {
        // The BelongsToCompany trait's branch scope handles filtering.
        // When a branch is selected in session, this returns the stock for that branch.
        // When no branch is selected (company user), this returns the first stock row
        // (use masterProductStocks() for the full collection across all locations).
        return $this->hasOne(MasterProductStock::class, 'product_id');
    }

    public function masterProductStocks(): HasMany
    {
        return $this->hasMany(MasterProductStock::class, 'product_id');
    }
}
