<?php

namespace Modules\Accounting\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class ReconStatement extends Model
{
    use BelongsToCompany;

    protected $table = 'acc_recon_statements';

    protected $fillable = [
        'company_id',
        'branch_id',
        'account_id',
        'period_start',
        'period_end',
        'opening_balance',
        'closing_balance',
        'source',
        'status',
        'confirmed_by',
        'confirmed_at',
        'created_by',
    ];

    protected $casts = [
        'period_start' => 'date:Y-m-d',
        'period_end' => 'date:Y-m-d',
        'opening_balance' => 'decimal:4',
        'closing_balance' => 'decimal:4',
        'confirmed_at' => 'datetime',
    ];

    public function lines()
    {
        return $this->hasMany(ReconLine::class, 'statement_id')->orderBy('line_date')->orderBy('id');
    }

    public function matches()
    {
        return $this->hasManyThrough(ReconMatch::class, ReconLine::class, 'statement_id', 'statement_line_id');
    }

    public function account()
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function isConfirmed(): bool
    {
        return $this->status === 'confirmed';
    }

    /** Statement-internal arithmetic: opening plus every imported line. */
    public function expectedClosing(): float
    {
        return round((float) $this->opening_balance + (float) $this->lines()->sum('amount'), 4);
    }
}
