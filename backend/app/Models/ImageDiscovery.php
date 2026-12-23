<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One image discovery run for a product (docs/IMAGE_DISCOVERY.md). */
class ImageDiscovery extends Model
{
    public const OPEN = ['pending', 'running'];

    protected $fillable = ['product_id', 'admin_id', 'status', 'identification', 'queries', 'notes'];

    protected function casts(): array
    {
        return ['identification' => 'array', 'queries' => 'array', 'notes' => 'array'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(ImageDiscoveryCandidate::class);
    }

    public function note(string $code): void
    {
        $this->update(['notes' => array_values(array_unique([...(array) $this->notes, $code]))]);
    }
}
