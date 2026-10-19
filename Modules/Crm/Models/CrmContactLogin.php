<?php

namespace Modules\Crm\Models;

use Illuminate\Database\Eloquent\Model;

class CrmContactLogin extends Model
{
    protected $table = 'crm_contact_logins';

    protected $fillable = [
        'contact_id', 'username', 'password', 'is_active', 'last_login_at',
        'failed_attempts', 'locked_until', 'password_changed_at',
    ];

    protected $hidden = ['password'];

    protected $casts = [
        'password' => 'hashed',
        'is_active' => 'boolean',
        'last_login_at' => 'datetime',
        'locked_until' => 'datetime',
        'password_changed_at' => 'datetime',
    ];

    public function contact()
    {
        return $this->belongsTo(CrmContact::class, 'contact_id');
    }
}
