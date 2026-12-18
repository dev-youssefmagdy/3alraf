<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The publication of one approved social_content suggestion on its platform (one row per suggestion). */
class SocialPost extends Model
{
    protected $fillable = ['suggestion_id', 'platform', 'status', 'external_id', 'permalink', 'error', 'attempts', 'scheduled_at', 'published_at', 'requested_by'];

    protected function casts(): array
    {
        return ['scheduled_at' => 'datetime', 'published_at' => 'datetime'];
    }

    public function suggestion(): BelongsTo
    {
        return $this->belongsTo(MarketingSuggestion::class, 'suggestion_id');
    }
}
