<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\BelongsToCompany;

class ProductAttributeValue extends Model
{
    use HasFactory, BelongsToCompany;

    protected $fillable = [
        'product_attribute_id',
        'company_id',
        'branch_id',
        'value',
        'code',
        'color_hex',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function attribute(): BelongsTo
    {
        return $this->belongsTo(ProductAttribute::class, 'product_attribute_id');
    }
}
