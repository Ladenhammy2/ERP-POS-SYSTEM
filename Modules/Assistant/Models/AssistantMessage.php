<?php

namespace Modules\Assistant\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantMessage extends Model
{
    protected $fillable = [
        'conversation_id', 'role', 'content', 'meta',
    ];

    protected $casts = [
        'meta' => 'array',
    ];

    // Every saved turn bumps conversations.updated_at so the sidebar
    // floats the most recently active chat to the top, ChatGPT-style.
    protected $touches = ['conversation'];

    public function conversation()
    {
        return $this->belongsTo(AssistantConversation::class, 'conversation_id');
    }
}
