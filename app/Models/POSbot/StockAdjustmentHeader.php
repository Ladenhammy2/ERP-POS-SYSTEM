<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\User;
use App\Models\POSbot\Product;

class StockAdjustmentHeader extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'stock_adjustment_headers';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'reference_no',
        'adjustment_date',
        'total_items',
        'net_quantity',
        'notes',
        'status',
        'created_by',
        'approved_by',
    ];

    protected $casts = [
        'adjustment_date' => 'date:Y-m-d',
        'total_items' => 'integer',
        'net_quantity' => 'decimal:4',
    ];

    protected $appends = ['value_added', 'value_written_off', 'net_value', 'total_value'];

    public function getValueAddedAttribute(): float
    {
        return (float) $this->items->where('direction', 'ADD')->sum(fn ($i) => $i->line_value);
    }

    public function getValueWrittenOffAttribute(): float
    {
        return (float) $this->items->where('direction', 'SUBTRACT')->sum(fn ($i) => $i->line_value);
    }

    public function getNetValueAttribute(): float
    {
        return $this->value_added - $this->value_written_off;
    }

    public function getTotalValueAttribute(): float
    {
        return $this->value_added + $this->value_written_off;
    }

    public function items()
    {
        return $this->hasMany(StockAdjustmentItem::class, 'stock_adjustment_header_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
