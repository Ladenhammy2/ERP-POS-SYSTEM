<?php

namespace App\Models\HRMbot;

use App\Models\BelongsToCompany;


use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    use HasFactory, BelongsToCompany;

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'holiday_date',
        'is_recurring',
    ];

    protected $casts = [
        'holiday_date' => 'date:Y-m-d',
        'is_recurring' => 'boolean',
    ];
}