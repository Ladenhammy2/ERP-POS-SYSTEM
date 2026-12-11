<?php

namespace Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\Branch;
use App\Models\User;

class Journal extends Model
{
    use BelongsToCompany;

    /**
     * Journals are transactional, not shared masters — a branch-restricted
     * user must not read company-level (NULL branch_id) entries such as
     * payroll accruals/payments. Report queries already exclude NULL-branch
     * journals for restricted users; the register now matches them. Writes
     * were always gated by LedgerService::assertJournalBranchAccess.
     */
    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'acc_journals';

    protected $fillable = [
        'company_id',
        'branch_id',
        'journal_no',
        'entry_date',
        'reference_number',
        'source_type',
        'source_id',
        'client_request_id',
        'memo',
        'currency_code',
        'fx_rate',
        'foreign_amount',
        'status',
        'reversed_by_journal_id',
        'created_by',
        'approved_by',
        'approved_at',
        'posted_at',
    ];

    protected $casts = [
        'entry_date' => 'date:Y-m-d',
        'posted_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public function lines()
    {
        return $this->hasMany(JournalLine::class, 'journal_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reversalJournal()
    {
        return $this->belongsTo(Journal::class, 'reversed_by_journal_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function isPosted(): bool
    {
        return $this->status === 'posted';
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public static function generateJournalNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "JRN-".now()->year."-";
        $key = 'accounting.journal:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'journal_no', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }
}
