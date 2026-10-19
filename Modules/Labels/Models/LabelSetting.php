<?php

namespace Modules\Labels\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabelSetting extends Model
{
    use BelongsToCompany;

    public const BARCODE_TYPES = ['CODE128', 'EAN13', 'UPCA', 'CODE39'];

    public const BARCODE_TYPE_LABELS = [
        'CODE128' => 'Code 128 (auto)',
        'EAN13' => 'EAN-13',
        'UPCA' => 'UPC-A',
        'CODE39' => 'Code 39',
    ];

    protected $fillable = [
        'company_id',
        'name',
        'description',
        'is_continuous',
        'width',
        'height',
        'paper_width',
        'paper_height',
        'top_margin',
        'left_margin',
        'row_distance',
        'col_distance',
        'stickers_in_one_row',
        'barcode_type',
        'is_default',
        'created_by',
    ];

    protected $casts = [
        'is_continuous' => 'boolean',
        'is_default' => 'boolean',
        'width' => 'decimal:4',
        'height' => 'decimal:4',
        'paper_width' => 'decimal:4',
        'paper_height' => 'decimal:4',
        'top_margin' => 'decimal:4',
        'left_margin' => 'decimal:4',
        'row_distance' => 'decimal:4',
        'col_distance' => 'decimal:4',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    /**
     * Mark this preset as the company's default — clears the flag on all
     * siblings within the same company scope.
     */
    public function setAsDefault(): void
    {
        static::where('id', '!=', $this->id)->update(['is_default' => false]);
        $this->forceFill(['is_default' => true])->save();
    }
}
