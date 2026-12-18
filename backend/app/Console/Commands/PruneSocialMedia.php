<?php

namespace App\Console\Commands;

use App\Enums\Marketing\SuggestionStatus;
use App\Enums\Marketing\SuggestionTypeKey;
use App\Models\MarketingSuggestion;
use App\Models\SocialPost;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Daily: the platforms keep their own copy of a published post's media, so the creative studio files (media disk, `creative/`) of posts
 * published more than --days ago are deleted. Only `creative/` is touched (never catalog images), and a file that a newer post or an
 * open suggestion still uses is kept.
 */
class PruneSocialMedia extends Command
{
    private const DIR = 'creative/';

    protected $signature = 'social:prune-media {--days=3 : delete the media this many days after publishing}';

    protected $description = 'Delete creative studio files of social posts published more than --days ago';

    public function handle(): int
    {
        $cutoff = now()->subDays(max(1, (int) $this->option('days')));
        $old = fn ($q) => $q->where('status', 'published')->where('published_at', '<=', $cutoff);

        $keep = [];
        $open = [SuggestionStatus::PENDING, SuggestionStatus::UNDER_REVIEW, SuggestionStatus::EDITED, SuggestionStatus::APPROVED, SuggestionStatus::APPLYING, SuggestionStatus::FAILED];
        MarketingSuggestion::query()->where('type', SuggestionTypeKey::SOCIAL_CONTENT)
            ->where(fn ($q) => $q->whereIn('status', $open)->orWhereHas('socialPost', fn ($p) => $p->whereNot($old)))
            ->select(['id', 'payload'])->chunkById(200, function ($rows) use (&$keep) {
                foreach ($rows as $s) {
                    $keep += array_flip($this->paths($s));
                }
            });

        $removed = 0;
        $disk = Storage::disk('media');
        SocialPost::query()->where($old)->with('suggestion:id,payload')->chunkById(200, function ($posts) use (&$removed, $keep, $disk) {
            foreach ($posts as $post) {
                foreach ($post->suggestion ? $this->paths($post->suggestion) : [] as $path) {
                    if (! isset($keep[$path]) && $disk->exists($path)) {
                        $removed += (int) $disk->delete($path);
                    }
                }
            }
        });
        $this->info('Removed: '.$removed);

        return self::SUCCESS;
    }

    /** @return list<string> media-disk paths under creative/ that the suggestion's post uses */
    private function paths(MarketingSuggestion $s): array
    {
        $base = rtrim((string) config('filesystems.disks.media.url'), '/').'/';
        $out = [];
        foreach ((array) (($s->payload ?? [])['media'] ?? []) as $url) {
            $path = is_string($url) && str_starts_with($url, $base) ? rawurldecode((string) strtok(substr($url, strlen($base)), '?#')) : '';
            if (str_starts_with($path, self::DIR) && ! str_contains($path, '..')) {
                $out[] = $path;
            }
        }

        return $out;
    }
}
