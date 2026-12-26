<?php

namespace App\Console\Commands;

use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Services\Social\SocialPublisher;
use Illuminate\Console\Command;

/**
 * Records the campaign posts a person has put on a manual platform (e.g. scheduled in TikTok Studio). The file lists their import keys
 * (social:import-campaign), one per line. A post that is not in the file is never touched, and running the same file again changes nothing.
 */
class MarkSocialPostsUploaded extends Command
{
    protected $signature = 'social:mark-uploaded {platform : a platform whose automatic posting is off} {file : text file, one import key per line}';

    protected $description = 'Record the campaign posts a person has uploaded to a manual platform (idempotent)';

    public function handle(SocialPublisher $publisher): int
    {
        $platform = (string) $this->argument('platform');
        $keys = is_file($file = (string) $this->argument('file')) ? array_unique(array_filter(array_map('trim', file($file)), 'strlen')) : [];
        if (! $keys || ! SocialAccount::for($platform)->isManual()) {
            $this->error($keys ? "Automatic posting is on for {$platform}: nothing was changed." : 'The file must hold one import key per line.');

            return self::FAILURE;
        }
        $posts = SocialPost::query()->where('platform', $platform)->whereHas('suggestion', fn ($q) => $q->whereIn('source_meta->import_key', $keys))
            ->with('suggestion:id,source_meta')->get()->keyBy(fn (SocialPost $p) => $p->suggestion->source_meta['import_key']);

        $done = ['scheduled' => 0, 'published' => 0, 'unchanged' => 0];
        foreach ($posts as $post) {
            $done[$publisher->markUploaded($post) ?? 'unchanged']++;
        }
        $missing = array_diff($keys, $posts->keys()->all());
        $this->info('Keys: '.count($keys).", now scheduled: {$done['scheduled']}, now published: {$done['published']}, unchanged: {$done['unchanged']}, not found: ".count($missing));
        $missing && $this->warn("No {$platform} post has these keys: ".implode(', ', $missing));

        return self::SUCCESS;
    }
}
