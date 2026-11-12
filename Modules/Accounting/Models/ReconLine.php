<?php

namespace Modules\Accounting\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class ReconLine extends Model
{
    use BelongsToCompany;

    public const STATUS_OPEN = 'open';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_MATCHED = 'matched';
    public const STATUS_BOOKED = 'booked';

    /** Coverage must agree to within this to count as resolved. */
    public const RESOLVED_TOLERANCE = 0.01;

    protected $table = 'acc_recon_lines';

    protected $fillable = [
        'company_id',
        'statement_id',
        'line_date',
        'description',
        'reference',
        'amount',
        'status',
        'booked_journal_id',
        'import_hash',
    ];

    protected $casts = [
        'line_date' => 'date:Y-m-d',
        'amount' => 'decimal:4',
    ];

    public function statement()
    {
        return $this->belongsTo(ReconStatement::class, 'statement_id');
    }

    public function matches()
    {
        return $this->hasMany(ReconMatch::class, 'statement_line_id');
    }

    public function bookedJournal()
    {
        return $this->belongsTo(Journal::class, 'booked_journal_id');
    }

    /**
     * Ledger-side amount covering this line: Σ debits for inflows,
     * Σ credits for outflows, across all matched journal lines.
     */
    public function coveredAmount(): float
    {
        $inflow = (float) $this->amount > 0;
        $matches = $this->relationLoaded('matches') ? $this->matches : $this->matches()->with('journalLine')->get();

        return round($matches->sum(fn (ReconMatch $m) => $inflow
            ? (float) ($m->journalLine?->debit ?? 0)
            : (float) ($m->journalLine?->credit ?? 0)), 4);
    }

    /**
     * Resolved = written off to a journal, or matched coverage equals the
     * statement amount within tolerance. Under- AND over-coverage both
     * leave the line unresolved — an over-pick is a data error, not a pass.
     */
    public function isResolved(): bool
    {
        if ($this->status === self::STATUS_BOOKED) {
            return true;
        }

        return abs($this->coveredAmount() - abs((float) $this->amount)) <= self::RESOLVED_TOLERANCE;
    }

    /**
     * Recompute the denormalized status column from current coverage.
     * Booked lines are driven by the write-off lifecycle, not matches.
     */
    public function syncStatus(): void
    {
        if ($this->status === self::STATUS_BOOKED) {
            return;
        }

        $target = abs((float) $this->amount);
        $covered = $this->coveredAmount();
        $status = $covered <= 0.005
            ? self::STATUS_OPEN
            : (abs($covered - $target) <= self::RESOLVED_TOLERANCE ? self::STATUS_MATCHED : self::STATUS_PARTIAL);

        if ($status !== $this->status) {
            $this->status = $status;
            $this->save();
        }
    }
}
