<?php

namespace App\Models\POSbot;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * Company-level tax rate. `is_group` rates compose sub-taxes (e.g. CGST+SGST);
 * their `rate` column stores the aggregate so the headline number is always
 * readable without resolving the pivot.
 */
class TaxRate extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'name',
        'rate',
        'is_group',
        'is_active',
    ];

    protected $casts = [
        'rate' => 'float',
        'is_group' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function subTaxes()
    {
        return $this->belongsToMany(self::class, 'tax_group_sub_taxes', 'tax_group_id', 'sub_tax_id');
    }

    public function parentGroups()
    {
        return $this->belongsToMany(self::class, 'tax_group_sub_taxes', 'sub_tax_id', 'tax_group_id');
    }

    public function products()
    {
        return $this->hasMany(Product::class, 'tax_rate_id');
    }

    /**
     * Resolved percentage — for groups, the sum of sub-tax rates.
     */
    public function effectiveRate(): float
    {
        if (! $this->is_group) {
            return (float) $this->rate;
        }

        $subs = $this->relationLoaded('subTaxes')
            ? $this->subTaxes
            : $this->subTaxes()->where('is_active', true)->get();

        return (float) $subs->where('is_active', true)->sum('rate');
    }
}
