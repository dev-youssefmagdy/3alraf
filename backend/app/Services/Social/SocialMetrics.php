<?php

namespace App\Services\Social;

use App\Models\SocialAccount;
use App\Models\SocialPost;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reads the public engagement of published posts from Meta and keeps the latest figures in `social_post_metrics`.
 * Read-only on the platform. A figure the platform does not return (missing permission, post too new) is left out, never guessed.
 * TikTok is skipped: the connected scopes (config social.tiktok_scopes) do not include video statistics.
 */
class SocialMetrics
{
    public function __construct(private SocialConnections $connections) {}

    /** @return array{updated:int,failed:int,skipped:int} */
    public function refresh(int $days = 30): array
    {
        $count = ['updated' => 0, 'failed' => 0, 'skipped' => 0];
        if (! Schema::hasTable('social_posts') || ! Schema::hasTable('social_post_metrics')) {
            return $count;
        }
        $posts = SocialPost::query()->where('status', 'published')->whereNotNull('external_id')->where('published_at', '>=', now()->subDays($days))->get();
        foreach ($posts as $post) {
            try {
                $metrics = $this->read($post);
            } catch (SocialException) {
                $count['failed']++;

                continue;
            }
            if ($metrics === null) {
                $count['skipped']++;

                continue;
            }
            DB::table('social_post_metrics')->updateOrInsert(['social_post_id' => $post->id],
                ['metrics' => json_encode($metrics), 'fetched_at' => now(), 'updated_at' => now(), 'created_at' => now()]);
            $count['updated']++;
        }

        return $count;
    }

    /** @return array<string,int>|null null when the platform is not supported or not connected */
    private function read(SocialPost $post): ?array
    {
        $account = SocialAccount::for($post->platform);
        if (! in_array($post->platform, ['facebook', 'instagram'], true) || ! $account->isConnected()) {
            return null;
        }
        $token = $account->credential('access_token');
        if ($post->platform === 'facebook') {
            $r = $this->connections->graph($post->external_id, ['fields' => 'reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0),shares'], token: $token);

            return array_filter(['likes' => data_get($r, 'reactions.summary.total_count'), 'comments' => data_get($r, 'comments.summary.total_count'),
                'shares' => data_get($r, 'shares.count')], 'is_numeric');
        }
        $r = $this->connections->graph($post->external_id, ['fields' => 'like_count,comments_count'], token: $token);
        $metrics = ['likes' => $r['like_count'] ?? null, 'comments' => $r['comments_count'] ?? null];
        try {   // insights need an extra permission and are refused for some formats: the basic counts above still stand
            foreach ((array) ($this->connections->graph($post->external_id.'/insights', ['metric' => 'reach,saved,shares'], token: $token)['data'] ?? []) as $row) {
                $metrics[$row['name'] ?? ''] = data_get($row, 'values.0.value');
            }
        } catch (SocialException) {
        }

        return array_filter(array_intersect_key($metrics, array_flip(['likes', 'comments', 'shares', 'reach', 'saved'])), 'is_numeric');
    }
}
