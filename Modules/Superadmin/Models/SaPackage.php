<?php

namespace Modules\Superadmin\Models;

use Illuminate\Database\Eloquent\Model;

class SaPackage extends Model
{
    protected $table = 'sa_packages';

    protected $fillable = [
        'name', 'description', 'price', 'interval', 'trial_days', 'grace_days',
        'branch_limit', 'user_limit', 'product_limit', 'invoice_limit', 'storage_limit_mb',
        'enabled_modules', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'price' => 'decimal:4',
        'enabled_modules' => 'array',
        'is_active' => 'boolean',
    ];

    public function subscriptions()
    {
        return $this->hasMany(SaSubscription::class, 'package_id');
    }

    /** Numeric limit keyed by resource — null means unlimited. */
    public function limitFor(string $resource): ?int
    {
        return $this->getAttribute("{$resource}_limit");
    }
}
