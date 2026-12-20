<?php

namespace App\Models;

use App\Models\Concerns\HasTranslations;
use Illuminate\Database\Eloquent\Model;

/** One push notification broadcast to every registered device (app + website), text per locale. */
class PushCampaign extends Model
{
    use HasTranslations;

    protected array $translatable = ['title', 'body'];

    protected $fillable = ['title', 'body', 'url', 'source', 'subject_id'];
}
