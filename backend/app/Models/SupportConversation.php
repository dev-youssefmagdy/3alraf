<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One customer thread on Facebook / Instagram: a DM thread, or one customer's comments on one post. */
class SupportConversation extends Model
{
    protected $fillable = ['platform', 'kind', 'thread_key', 'customer_id', 'customer_name', 'post_id', 'status', 'ai_paused', 'assigned_to',
        'intent', 'confidence', 'unread', 'last_customer_at', 'last_message_at'];

    protected function casts(): array
    {
        return ['ai_paused' => 'bool', 'last_customer_at' => 'datetime', 'last_message_at' => 'datetime'];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'conversation_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Marketer::class, 'assigned_to');
    }

    /** Settings key of this conversation's reply mode: facebook_dm, instagram_comment, … */
    public function channel(): string
    {
        return $this->platform.'_'.$this->kind;
    }

    public function displayName(): string
    {
        return $this->customer_name ?: '#'.substr($this->customer_id, -6);
    }
}
