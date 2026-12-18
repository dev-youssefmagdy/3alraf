<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One item of business memory (brand guideline, owner preference, market report, campaign feedback...). Archived items are hidden, not deleted. */
class MarketingMemory extends Model
{
    protected $fillable = ['kind', 'title', 'body', 'data', 'occurred_on', 'source', 'token_id', 'marketer_id', 'archived_at'];

    protected function casts(): array
    {
        return ['data' => 'array', 'occurred_on' => 'date', 'archived_at' => 'datetime'];
    }
}
