<?php

namespace Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Models\User;

class AccPeriod extends Model
{
    use BelongsToCompany;

    protected $table = 'acc_periods';

    protected $fillable = [
        'company_id',
        'year',
        'month',
        'closed_at',
        'closed_by',
        'reopened_at',
        'reopened_by',
        'reopen_reason',
    ];

    protected $casts = [
        'closed_at' => 'datetime',
        'reopened_at' => 'datetime',
    ];

    public function closer()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function reopener()
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    /**
     * A period is closed only when the last close is newer than the last
     * reopen — both timestamps are kept so the history survives.
     */
    public function isClosed(): bool
    {
        return $this->closed_at !== null
            && ($this->reopened_at === null || $this->closed_at > $this->reopened_at);
    }

    /**
     * Earliest acceptable entry date for manually initiated journals.
     * Once a company starts closing periods, manual entries may not be
     * backdated before its earliest (still-)closed month — that is the
     * boundary between "open history" and "managed periods". When nothing
     * has ever been closed, any past date is allowed (new companies
     * catching up their books).
     */
    public static function manualEntryFloor(int $companyId): string
    {
        $earliestClosed = static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNotNull('closed_at')
            ->where(fn ($q) => $q->whereNull('reopened_at')
                ->orWhereColumn('closed_at', '>', 'reopened_at'))
            ->orderBy('year')
            ->orderBy('month')
            ->first(['year', 'month']);

        return $earliestClosed
            ? sprintf('%04d-%02d-01', $earliestClosed->year, $earliestClosed->month)
            : '2000-01-01';
    }
}
