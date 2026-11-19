<?php

namespace Modules\Assistant\Models;

use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AssistantConversation extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'user_id', 'title',
    ];

    public function messages()
    {
        return $this->hasMany(AssistantMessage::class, 'conversation_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
