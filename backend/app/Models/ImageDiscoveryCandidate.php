<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A web picture found for a product. `scores` is null until it was downloaded and measured; `backup` holds the image it replaced. */
class ImageDiscoveryCandidate extends Model
{
    protected $fillable = ['image_discovery_id', 'url_hash', 'image_url', 'thumbnail_url', 'page_url', 'title', 'source', 'origin', 'width', 'height',
        'similarity', 'scores', 'score', 'license', 'applied_at', 'applied_by', 'applied_image_id', 'backup', 'restored_at'];

    protected function casts(): array
    {
        return ['scores' => 'array', 'backup' => 'array', 'similarity' => 'float', 'applied_at' => 'datetime', 'restored_at' => 'datetime'];
    }

    public function discovery(): BelongsTo
    {
        return $this->belongsTo(ImageDiscovery::class, 'image_discovery_id');
    }

    /** Applied and not yet restored: this picture is the product's main image now. */
    public function isLive(): bool
    {
        return $this->applied_at !== null && $this->restored_at === null;
    }
}
