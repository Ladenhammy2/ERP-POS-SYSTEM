<?php

namespace Modules\LoyaltyPromotions\Models;

use App\Models\BelongsToCompany;
use App\Models\POSbot\Sale;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LpOfflineAudit extends Model
{
    use HasFactory, BelongsToCompany;

    protected $table = 'lp_offline_audits';

    protected $fillable = [
        'company_id',
        'sale_id',
        'device_id',
        'offline_ref',
        'type',
        'details_json',
        'status',
    ];

    protected $casts = [
        'details_json' => 'array',
    ];

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }
}
