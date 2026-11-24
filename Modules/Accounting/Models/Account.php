<?php

namespace Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Models\Branch;

class Account extends Model
{
    use BelongsToCompany;

    protected $table = 'acc_accounts';

    protected $fillable = [
        'company_id',
        'branch_id',
        'account_number',
        'name',
        'account_type',
        'account_sub_type',
        'parent_id',
        'current_balance',
        'is_system',
        'is_active',
        'is_payment_account',
        'bank_account_number',
        'description',
    ];

    protected $casts = [
        'current_balance' => 'decimal:4',
        'is_system' => 'boolean',
        'is_active' => 'boolean',
        'is_payment_account' => 'boolean',
    ];

    public function parent()
    {
        return $this->belongsTo(Account::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Account::class, 'parent_id')->orderBy('account_number');
    }

    public function journalLines()
    {
        return $this->hasMany(JournalLine::class, 'account_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Debit-normal types: debit increases balance.
     * Credit-normal types (liability, equity, income): credit increases balance.
     */
    public function isDebitNormal(): bool
    {
        return in_array($this->account_type, ['asset', 'expense'], true);
    }

    /**
     * Signed balance of journal lines within an optional date window,
     * normalized so a positive value means the account's normal side.
     * 'posted' AND 'voided' both count — a voided original plus its posted
     * mirror reversal net to zero, matching current_balance maintenance.
     */
    public function balance(?string $from = null, ?string $to = null): float
    {
        $query = $this->journalLines()
            ->whereHas('journal', function ($q) use ($from, $to) {
                $q->whereIn('status', ['posted', 'voided']);
                if ($from) {
                    $q->where('entry_date', '>=', $from);
                }
                if ($to) {
                    $q->where('entry_date', '<=', $to);
                }
            });

        $net = (float) $query->selectRaw('COALESCE(SUM(debit) - SUM(credit), 0) as net')->value('net');

        return $this->isDebitNormal() ? $net : -$net;
    }
}
