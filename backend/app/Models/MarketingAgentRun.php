<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One run of an AI department agent: what was asked, how it ended (started | succeeded | failed), which tools it used. */
class MarketingAgentRun extends Model
{
    protected $fillable = ['agent', 'request', 'status', 'summary', 'tools', 'error', 'token_id', 'finished_at'];

    protected function casts(): array
    {
        return ['tools' => 'array', 'finished_at' => 'datetime'];
    }
}
