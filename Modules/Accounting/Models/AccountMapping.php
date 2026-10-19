<?php

namespace Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Models\Branch;

class AccountMapping extends Model
{
    use BelongsToCompany;

    protected $table = 'acc_account_mappings';

    protected $fillable = [
        'company_id',
        'branch_id',
        'key',
        'account_id',
    ];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
