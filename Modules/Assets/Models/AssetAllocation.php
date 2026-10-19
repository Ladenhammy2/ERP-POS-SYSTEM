<?php

namespace Modules\Assets\Models;

use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AssetAllocation extends Model
{
    use BelongsToCompany;

    protected $table = 'ast_allocations';

    protected $fillable = [
        'company_id', 'branch_id', 'allocation_code', 'asset_id', 'receiver_id',
        'allocated_qty', 'allocated_date', 'reason', 'status',
        'revoke_code', 'revoked_date', 'revoke_reason', 'revoked_by', 'created_by',
    ];

    protected $casts = [
        'allocated_date' => 'date:Y-m-d',
        'revoked_date' => 'date:Y-m-d',
        'allocated_qty' => 'integer',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function asset()
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'receiver_id');
    }

    public function revokedBy()
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
