<?php

namespace Modules\Accounting\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class AccountSubType extends Model
{
    use BelongsToCompany;

    protected $table = 'acc_account_sub_types';

    protected $fillable = [
        'company_id',
        'code',
        'name',
        'account_type',
        'is_system',
        'is_active',
        'description',
    ];

    protected $casts = [
        'is_system' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * Accounts referencing this sub-type's code under the same account type.
     * The link is by code string, not FK — scoped by type since the same code
     * may exist under multiple types (e.g. 'payroll').
     */
    public function accountsCount(): int
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $this->company_id)
            ->where('account_type', $this->account_type)
            ->where('account_sub_type', $this->code)
            ->count();
    }
}
