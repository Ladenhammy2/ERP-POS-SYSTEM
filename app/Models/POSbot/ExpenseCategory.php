<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpenseCategory;

class ExpenseCategory extends Model
{
    use BelongsToCompany;

    protected $table = 'expense_categories';

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'code',
        'parent_id',
        'description',
        'status',
    ];

    protected $casts = [
        'status' => 'string',
    ];

    public function expenses()
    {
        return $this->hasMany(Expense::class, 'category_id');
    }

    public function parent()
    {
        return $this->belongsTo(ExpenseCategory::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(ExpenseCategory::class, 'parent_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
