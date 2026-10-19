<?php

namespace Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A device's FCM registration token. User-scoped rather than company-scoped:
 * the device belongs to a person, and DispatchService already restricts push
 * recipients to the company's own staff.
 */
class NtfPushToken extends Model
{
    protected $table = 'ntf_push_tokens';

    protected $fillable = ['user_id', 'token', 'platform', 'device_name', 'last_used_at'];

    protected $hidden = ['token'];

    protected $casts = ['last_used_at' => 'datetime'];
}
