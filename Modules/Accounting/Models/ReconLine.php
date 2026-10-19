<?php

namespace Modules\Accounting\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class ReconLine extends Model
{
    use BelongsToCompany;

    protected $table = 'acc_recon_lines';

    protected $fillable = [
        'company_id',
        'statement_id',
        'line_date',
        'description',
        'reference',
        'amount',
        'matched_journal_line_id',
        'match_type',
        'matched_at',
    ];

    protected $casts = [
        'line_date' => 'date:Y-m-d',
        'amount' => 'decimal:4',
        'matched_at' => 'datetime',
    ];

    public function statement()
    {
        return $this->belongsTo(ReconStatement::class, 'statement_id');
    }

    public function journalLine()
    {
        return $this->belongsTo(JournalLine::class, 'matched_journal_line_id');
    }
}
