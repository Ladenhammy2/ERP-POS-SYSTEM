<?php

namespace Modules\Accounting\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class ReconMatch extends Model
{
    use BelongsToCompany;

    protected $table = 'acc_recon_matches';

    protected $fillable = [
        'company_id',
        'statement_line_id',
        'journal_line_id',
        'match_type',
        'matched_by',
        'matched_at',
    ];

    protected $casts = [
        'matched_at' => 'datetime',
    ];

    public function statementLine()
    {
        return $this->belongsTo(ReconLine::class, 'statement_line_id');
    }

    public function journalLine()
    {
        return $this->belongsTo(JournalLine::class, 'journal_line_id');
    }
}
