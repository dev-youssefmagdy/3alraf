<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\SocialPost;
use App\Services\Social\SocialException;
use App\Services\Support\SupportCatalog;
use App\Services\Support\SupportInbox;
use App\Services\Support\SupportSettings;
use App\Services\Support\TiktokComments as Tiktok;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Every 5 minutes, while the TikTok comments channel is on: brings the new comments of our latest videos into the support inbox (TikTok sends no
 * webhook here). Comments older than the moment the channel was switched on are left alone, so are those we already answered in the app.
 *
 * shortcut: the 20 latest videos and top-level comments only, page further when older videos still get questions
 */
class TiktokComments extends Command
{
    protected $signature = 'support:tiktok-comments';

    protected $description = 'Bring new TikTok comments into the support inbox';

    public function handle(Tiktok $tiktok, SupportInbox $inbox, SupportCatalog $catalog): int
    {
        Setting::flush();
        $s = Tiktok::state();
        if (! SupportSettings::get('enabled') || SupportSettings::get('modes.tiktok_comment') === 'manual' || $s['access_token'] === '') {
            if ($s['since']) {
                Tiktok::save(['since' => null]);
            }

            return self::SUCCESS;
        }
        if (in_array($s['error'], ['no_tools', 'signed_out'], true)) {
            return self::SUCCESS;   // only a new sign-in changes that
        }
        if (! $s['since']) {
            Tiktok::save(['since' => now()->timestamp]);

            return self::SUCCESS;
        }
        try {
            $posts = SocialPost::query()->with('suggestion')->where(['platform' => 'tiktok', 'status' => 'published'])->latest('id')->limit(200)->get();
            foreach ($tiktok->videos() as $video) {
                $refs = null;
                foreach ($tiktok->comments((string) $video['item_id']) as $c) {
                    if (($c['owner'] ?? false) || (int) ($c['create_time'] ?? 0) < $s['since'] || collect($c['reply_list'] ?? [])->contains('owner', true) || ! isset($c['comment_id'], $c['unique_identifier'])) {
                        continue;
                    }
                    $refs ??= $this->refs($posts, (string) ($video['caption'] ?? ''), $catalog);
                    $inbox->receive('tiktok', 'comment', (string) $c['unique_identifier'], $c['display_name'] ?? $c['username'] ?? null, (string) $c['comment_id'], (string) ($c['text'] ?? ''),
                        (string) $video['item_id'], (int) $c['create_time'] * 1000, $refs);
                }
            }
            if ($s['error']) {
                Tiktok::save(['error' => null]);
            }
        } catch (SocialException $e) {
            if (Tiktok::state()['error'] !== 'signed_out') {
                Tiktok::save(['error' => mb_substr($e->getMessage(), 0, 300)]);   // shown in the settings, tried again next time
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Our videos are uploaded by hand, so TikTok's id is not in social_posts: the caption says which post it is. */
    private function refs(Collection $posts, string $caption, SupportCatalog $catalog): array
    {
        $start = fn (string $text) => mb_substr((string) preg_replace('/[^\p{L}\p{N}]+/u', '', SupportCatalog::normalise($text)), 0, 40);
        $key = $start($caption);
        $post = $posts->first(fn (SocialPost $p) => collect((array) ($p->suggestion?->payload['caption'] ?? []))
            ->contains(fn ($text) => mb_strlen($own = $start((string) $text)) >= 10 && str_starts_with($key, $own)));   // hashtags may follow
        $target = $post ? $catalog->ofSuggestion($post) : null;

        return $target && $target['type'] !== 'search' ? ['links' => $catalog->url($target, 'ar')] : [];
    }
}
