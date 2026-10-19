<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Department extends Model
{
    use HasFactory, BelongsToCompany;

    protected $fillable = [
        'name',
        'code',
        'description',
        'head_of_department_id',
        'status',
        'company_id',
        'branch_id',
        'client_request_id',
    ];

    protected $casts = [
        'status' => 'string',
    ];

    public function employees()
    {
        return $this->hasMany(Employee::class);
    }

    public function headOfDepartment(): BelongsTo
    {
        // The head label must resolve for any user who can see the
        // department — including branch-restricted users viewing a shared
        // company-level department whose head sits in another branch.
        // Company scope stays enforced; only branch narrowing is lifted.
        return $this->belongsTo(Employee::class, 'head_of_department_id')
            ->withoutGlobalScope('branch');
    }
}
