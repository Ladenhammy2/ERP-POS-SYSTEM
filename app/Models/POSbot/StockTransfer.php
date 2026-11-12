<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Models\POSbot\StockTransferItem;

class StockTransfer extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'stock_transfers';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'transfer_number',
        'source_branch_id',
        'destination_branch_id',
        'dispatch_date',
        'received_date',
        'carrier_name',
        'reference_no',
        'notes',
        'total_items',
        'total_quantity',
        'total_value',
        'status',
        'created_by',
        'received_by',
    ];

    protected $casts = [
        'dispatch_date' => 'date:Y-m-d',
        'received_date' => 'date:Y-m-d',
        'total_items' => 'integer',
        'total_quantity' => 'decimal:4',
        'total_value' => 'decimal:4',
    ];

    public function items()
    {
        return $this->hasMany(StockTransferItem::class, 'stock_transfer_id');
    }

    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function sourceBranch()
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function destinationBranch()
    {
        return $this->belongsTo(Branch::class, 'destination_branch_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public static function generateTransferNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "STR-".now()->year."-";
        $key = 'posbot.stock_transfer:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'transfer_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }

    public static function peekTransferNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "STR-".now()->year."-";
        $key = 'posbot.stock_transfer:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::peekForColumn($key, (new static)->getTable(), 'transfer_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }
}
