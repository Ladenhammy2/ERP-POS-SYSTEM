<?php

namespace Modules\Assets\Models;

use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AssetCategory extends Model
{
    use BelongsToCompany;

    protected $table = 'ast_categories';

    protected $fillable = [
        'company_id', 'branch_id', 'name', 'description', 'created_by',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assets()
    {
        return $this->hasMany(Asset::class, 'category_id');
    }
}
