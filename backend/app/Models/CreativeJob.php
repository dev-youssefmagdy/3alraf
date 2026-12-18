<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One creative studio job (config/creative.php). A succeeded job's `result.files` are assets of the library. */
class CreativeJob extends Model
{
    public const OPEN = ['queued', 'running'];

    protected $fillable = ['kind', 'engine', 'status', 'title', 'product_id', 'input', 'result', 'error', 'worker', 'token_id', 'worker_token_id', 'claimed_at', 'finished_at'];

    protected function casts(): array
    {
        return ['input' => 'array', 'result' => 'array', 'claimed_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
