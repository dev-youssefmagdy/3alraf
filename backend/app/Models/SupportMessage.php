<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One message of a support conversation: customer (in), AI or human reply (out), or an internal note. AI drafts wait as `suggested`. */
class SupportMessage extends Model
{
    protected $fillable = ['conversation_id', 'platform', 'external_id', 'direction', 'author', 'body', 'status', 'meta', 'error', 'sent_by', 'created_at'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(SupportConversation::class, 'conversation_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(Marketer::class, 'sent_by');
    }
}
