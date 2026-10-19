<?php

namespace Modules\Assets\Models;

use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\POSbot\Expense;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AssetMaintenance extends Model
{
    use BelongsToCompany;

    protected $table = 'ast_maintenances';

    public const STATUS_PENDING = 'pending';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'company_id', 'branch_id', 'maintenance_code', 'asset_id', 'assigned_to',
        'details', 'maintenance_note', 'status', 'cost',
        'start_date', 'completion_date', 'attachment', 'expense_id', 'created_by',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'completion_date' => 'date:Y-m-d',
        'cost' => 'decimal:4',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function asset()
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function expense()
    {
        return $this->belongsTo(Expense::class, 'expense_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
