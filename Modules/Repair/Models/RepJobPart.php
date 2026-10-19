<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use App\Models\POSbot\Product;
use Illuminate\Database\Eloquent\Model;

class RepJobPart extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_job_parts';

    protected $fillable = [
        'company_id', 'job_sheet_id', 'product_id',
        'quantity', 'unit_price', 'status',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'unit_price' => 'decimal:4',
    ];

    public function jobSheet()
    {
        return $this->belongsTo(RepJobSheet::class, 'job_sheet_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
