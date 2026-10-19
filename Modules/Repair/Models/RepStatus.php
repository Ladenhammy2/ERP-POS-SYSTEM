<?php

namespace Modules\Repair\Models;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class RepStatus extends Model
{
    use BelongsToCompany;

    protected $table = 'rep_statuses';

    protected $fillable = [
        'company_id', 'name', 'color', 'sort_order',
        'is_default', 'is_terminal', 'releases_device', 'notify_customer',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'is_terminal' => 'boolean',
        'releases_device' => 'boolean',
        'notify_customer' => 'boolean',
        'sort_order' => 'integer',
    ];
}
