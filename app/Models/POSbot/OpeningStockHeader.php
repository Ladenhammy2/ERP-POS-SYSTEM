<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Models\User;
use App\Models\POSbot\Product;

class OpeningStockHeader extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'opening_stock_headers';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'product_id',
        'reference_no',
        'entry_date',
        'total_amount',
        'notes',
        'status',
        'created_by',
    ];

    protected $casts = [
        'entry_date' => 'date:Y-m-d',
        'total_amount' => 'decimal:4',
    ];

    public function items()
    {
        return $this->hasMany(OpeningStockItem::class, 'opening_stock_header_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
