<?php

namespace App\Console\Commands;

use App\DTOs\Marketing\SuggestionInput;
use App\Enums\Marketing\SuggestionExecutionStatus;
use App\Enums\Marketing\SuggestionSource;
use App\Enums\Marketing\SuggestionTypeKey;
use App\Models\Marketer;
use App\Models\MarketingSuggestion;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Services\Marketing\Suggestions\SuggestionActor;
use App\Services\Marketing\Suggestions\SuggestionEngine;
use App\Services\Marketing\Suggestions\SuggestionHasher;
use App\Services\Marketing\Suggestions\Types\SocialContentSuggestionType;
use App\Services\Social\SocialConnections;
use App\Services\Social\SocialPublisher;
use App\Support\Marketing\MarketingPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

/**
 * Bulk approval of the campaign posts (owner decision: they go out at their time without a click on each one). Reads a JSON list of
 * rows {key, title, platform, format, caption{ar,en?}, hashtags[]?, cta?, link?, media[]? (public https), media_brief?, campaign?,
 * scheduled_at (Africa/Cairo), product_id? | category_id?} and makes each one an applied `social_content` suggestion with its scheduled
 * `social_posts` row, through the same engine steps as the panel (create → approve → apply) in the name of the first active marketer-owner.
 * `key` is the row's own stable id: a second run with the same key updates the post that is still waiting and never makes a second one;
 * a post already sent is left alone. One invalid row stops the whole import before anything is written. Nothing is ever deleted.
 */
class ImportSocialCampaign extends Command
{
    private const WORKFLOW = 'campaign-import';

    private const TIMEZONE = 'Africa/Cairo';

    private const PAYLOAD = ['platform', 'format', 'caption', 'hashtags', 'cta', 'link', 'media', 'media_brief', 'campaign'];

    /** What each platform's publisher really does with a format (a story or reel sent to Facebook / TikTok would go out as a plain post). */
    private const FORMATS = ['instagram' => ['post', 'carousel', 'reel', 'video', 'story'], 'facebook' => ['post', 'carousel', 'video'], 'tiktok' => ['post', 'carousel', 'video']];

    private const PRICE = '/[\d٠-٩]\s*(?:جنيه|جنية|ج\.م|EGP|\bL\.?E\b)|(?:جنيه|جنية|EGP|\bL\.?E\b)\s*[\d٠-٩]/iu';

    /** Owner rule of 2026-12-25: cash on delivery is not offered for now. Drop this check (and its warning) when it is switched on. */
    private const CASH_ON_DELIVERY = '/عند\s+ال[اإ]ستلام|استلم[يى]?\s+وادفع|cash\s+on\s+delivery|\bCOD\b/iu';

    protected $signature = 'social:import-campaign {file : JSON file with the list of posts} {--dry-run : validate and print the summary, write nothing}';

    protected $description = 'Import campaign social posts as approved, scheduled posts (idempotent on each row\'s key)';

    public function handle(SuggestionEngine $engine): int
    {
        app()->setLocale('en');
        $rows = is_file($file = (string) $this->argument('file')) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            $this->error('The file must be a JSON list of posts.');

            return self::FAILURE;
        }
        $by = Marketer::role(MarketingPermissions::OWNER_ROLE)->where('is_active', true)->orderBy('id')->first();
        if (! $by) {
            $this->error('No active marketer-owner account to approve the posts (php artisan marketer:create --owner).');

            return self::FAILURE;
        }
        /** @var SocialContentSuggestionType $handler */
        $handler = $engine->registry()->get(SuggestionTypeKey::SOCIAL_CONTENT->value);
        $imported = MarketingSuggestion::query()->where('type', SuggestionTypeKey::SOCIAL_CONTENT)->where('source_meta->workflow', self::WORKFLOW)
            ->with('socialPost')->get()->keyBy(fn (MarketingSuggestion $s) => (string) ($s->source_meta['import_key'] ?? ''));

        $items = [];
        $errors = [];
        $sent = 0;
        $onFacebook = 0;
        $different = [];
        $priced = [];
        $cashOnDelivery = [];
        foreach ($rows as $i => $row) {
            $key = is_array($row) && is_string($row['key'] ?? null) ? $row['key'] : '';
            $old = $imported->get($key);
            if (in_array($old?->socialPost?->status, ['publishing', 'scheduled', 'published'], true)) {
                $sent++;   // already out, or the platform holds it: the row is history, whatever it says now
                if ($old->socialPost->status === 'scheduled' && $old->socialPost->platform === 'facebook') {
                    $onFacebook++;
                    $body = $this->read($row, $handler, false, true)[0]['body'] ?? null;
                    if (! $body || SuggestionHasher::content($old->type->value, $body['target_entity_type'], $body['target_entity_id'], $body['payload']) !== $old->content_hash) {
                        $different[] = $key;
                    }
                }

                continue;
            }
            [$item, $rowErrors] = is_array($row) ? $this->read($row, $handler, isset($items[$key]), $imported->has($key)) : [null, ['not an object']];
            foreach ($rowErrors as $e) {
                $errors[] = 'Row '.($i + 1).($key !== '' ? " [{$key}]" : '').": {$e}";
            }
            if ($item) {
                $items[$key] = $item;
                preg_match(self::PRICE, $text = SocialPublisher::text($item['body']['payload'])) && $priced[] = $i + 1;
                preg_match(self::CASH_ON_DELIVERY, $text) && $cashOnDelivery[] = $i + 1;
            }
        }

        $platforms = collect($items)->countBy(fn (array $it) => $it['body']['payload']['platform']);
        $times = array_column($items, 'at');
        $new = count(array_diff_key($items, $imported->all()));
        $this->line('Rows: '.count($rows).($platforms->isEmpty() ? '' : ' ('.$platforms->map(fn (int $c, string $p) => "{$p} {$c}")->implode(', ').'), '
            .min($times)->setTimezone(self::TIMEZONE)->format('Y-m-d H:i').' to '.max($times)->setTimezone(self::TIMEZONE)->format('Y-m-d H:i').' '.self::TIMEZONE));
        $this->line("New: {$new}, already imported (updated if the row changed): ".(count($items) - $new).", already sent (left alone): {$sent}");
        foreach ($platforms->keys() as $platform) {
            $account = SocialAccount::for($platform);
            match (true) {
                $account->isManual() => $this->line("Automatic posting is off for {$platform}: its posts are only recorded, a person uploads them (social:mark-uploaded)."),
                ! $account->isConnected() => $this->warn("The {$platform} account is not connected: its posts will fail at their time unless it is connected before."),
                default => null,
            };
        }
        ($waiting = count(array_filter(array_column($items, 'waiting')))) && $this->warn("{$waiting} post(s) are for a product / category that is not active: each one waits until it is.");
        ($unused = count(array_filter($items, fn (array $it) => isset($it['body']['payload']['link']) && $it['body']['payload']['platform'] !== 'facebook')))
            && $this->warn("{$unused} post(s) carry a link on Instagram / TikTok, where it is not used.");
        $onFacebook && $this->warn("{$onFacebook} of the posts left alone are only scheduled on Facebook: change those in Meta Business Suite.");
        $different && $this->warn('The file now says something else than what Facebook was given in rows: '.implode(', ', $different));
        $priced && $this->warn('The text seems to mention a price (owner rule: no prices in posts) in rows: '.implode(', ', $priced));
        $cashOnDelivery && $this->warn('The text mentions cash on delivery (owner rule: not offered for now) in rows: '.implode(', ', $cashOnDelivery));
        if ($errors) {
            array_map(fn (string $e) => $this->error($e), $errors);
            $this->error(count($errors).' error(s): nothing was imported.');

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            $this->info('Dry run: the file is valid, nothing was written.');

            return self::SUCCESS;
        }

        $done = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'sent' => 0, 'failed' => 0];
        foreach ($items as $key => $item) {
            try {
                $done[DB::transaction(fn () => $this->save($engine, $by, $item, $imported->get($key)))]++;
            } catch (Throwable $e) {
                $done['failed']++;
                $this->error("[{$key}] ".$e->getMessage());
            }
        }
        $this->info("Created: {$done['created']}, updated: {$done['updated']}, unchanged: {$done['unchanged']}, sent meanwhile (left alone): {$done['sent']}, failed: {$done['failed']}");

        return $done['failed'] ? self::FAILURE : self::SUCCESS;
    }

    /**
     * One row as a suggestion body, or the reasons it cannot be imported.
     *
     * @return array{0: ?array{at: CarbonImmutable, waiting: bool, body: array<string, mixed>}, 1: list<string>}
     */
    private function read(array $row, SocialContentSuggestionType $handler, bool $repeated, bool $imported): array
    {
        $type = isset($row['product_id']) ? 'product' : (isset($row['category_id']) ? 'category' : null);
        $errors = Validator::make(['payload' => Arr::only($row, self::PAYLOAD)] + $row, [
            'key' => ['required', 'string', 'max:100'], 'title' => ['required', 'string', 'min:3', 'max:200'], 'scheduled_at' => ['required', 'date'],
            'product_id' => ['nullable', 'integer', 'min:1', 'prohibits:category_id'], 'category_id' => ['nullable', 'integer', 'min:1'],
        ] + $handler->rules($type))->errors()->all();
        if ($unknown = array_diff(array_keys($row), self::PAYLOAD, ['key', 'title', 'scheduled_at', 'product_id', 'category_id'])) {
            $errors[] = 'unknown field(s): '.implode(', ', $unknown);
        }
        if ($repeated) {
            $errors[] = 'the same key is used by an earlier row';
        }
        if ($errors) {
            return [null, $errors];
        }

        $at = CarbonImmutable::parse($row['scheduled_at'], self::TIMEZONE)->setTimezone(config('app.timezone'));
        $payload = $handler->normalize(Arr::only($row, self::PAYLOAD) + ['suggested_publish_at' => $at->format('Y-m-d H:i:s')], $type);
        $target = $handler->resolveTarget($type, (int) ($row[$type.'_id'] ?? 0));
        $media = (array) ($payload['media'] ?? []);
        $errors = array_values($handler->check($payload, $target)['errors']);
        if ($type && ! $target) {
            $errors[] = "{$type} #".$row[$type.'_id'].' does not exist';
        }
        if (! $imported && $at->isPast() && ! SocialAccount::for($payload['platform'])->isManual()) {
            $errors[] = 'scheduled_at is in the past (the post would go out at once)';
        }
        if (! in_array($payload['format'], self::FORMATS[$payload['platform']], true)) {
            $errors[] = "{$payload['platform']} does not take the format {$payload['format']}";
        } elseif (in_array($payload['format'], ['reel', 'video'], true) && (count($media) !== 1 || ! SocialPublisher::isVideo($media[0]))) {
            $errors[] = __('marketing.social.rules.one_video');
        }
        if ($payload['platform'] === 'facebook' && $media && isset($payload['link']) && ! str_contains(SocialPublisher::text($payload), $payload['link'])) {
            $errors[] = 'Facebook shows `link` only on a post without media: put the URL in the caption';
        }
        if ($errors) {
            return [null, array_values(array_unique($errors))];
        }
        $body = ['title' => trim($row['title']), 'payload' => $payload, 'target_entity_type' => $type, 'target_entity_id' => $target?->getKey(),
            'source_meta' => ['workflow' => self::WORKFLOW, 'import_key' => $row['key']]];
        $waiting = app(SocialPublisher::class)->blocked((new SocialPost)->setRelation('suggestion', new MarketingSuggestion($body))) !== null;

        return [['at' => $at, 'waiting' => $waiting, 'body' => $body], []];
    }

    /**
     * Writes one row (inside a transaction: a failure leaves nothing of it behind) and says what happened to it.
     *
     * @param  array{at: CarbonImmutable, waiting: bool, body: array<string, mixed>}  $item
     */
    private function save(SuggestionEngine $engine, Marketer $by, array $item, ?MarketingSuggestion $old): string
    {
        $input = SuggestionInput::fromArray(SuggestionTypeKey::SOCIAL_CONTENT->value, $item['body'], SuggestionSource::SCHEDULED->value);
        if (! $old) {
            [$s] = $engine->create($input, SuggestionActor::marketer($by));
            $engine->approve($s, $by, 'campaign import');
            $exec = $engine->apply($s->fresh(), $by);
            if ($exec->status === SuggestionExecutionStatus::FAILED) {
                throw new RuntimeException((string) $exec->error);
            }

            return 'created';
        }
        // the row lock makes the scheduler wait: it then sends the new content, or it has already taken the post and nothing is changed
        $post = SocialPost::query()->where('suggestion_id', $old->id)->lockForUpdate()->firstOrFail();
        if (! in_array($post->status, ['queued', 'failed'], true)) {
            return 'sent';
        }
        $changed = $engine->amend($old, $input, SuggestionActor::marketer($by));
        $post->fill(['platform' => $item['body']['payload']['platform'], 'scheduled_at' => $item['at']]);
        if ($post->status === 'failed' && $item['at']->isFuture() && in_array($post->error, SocialConnections::passedWhileManual(), true)) {
            $post->fill(['status' => 'queued', 'error' => null]);   // it was never sent: with a new time it waits again
        }
        $changed = $post->isDirty() || $changed;
        $post->save();

        return $changed ? 'updated' : 'unchanged';
    }
}
