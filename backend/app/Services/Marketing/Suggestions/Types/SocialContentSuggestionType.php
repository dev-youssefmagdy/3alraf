<?php

namespace App\Services\Marketing\Suggestions\Types;

use App\Enums\Marketing\SuggestionTypeKey;
use App\Jobs\PublishSocialPostJob;
use App\Models\Category;
use App\Models\MarketingSuggestion;
use App\Models\Product;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Services\Marketing\Suggestions\ApplyResult;
use App\Services\Marketing\Suggestions\SuggestionException;
use App\Services\Social\SocialPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * One social post for ONE platform (facebook | instagram | tiktok): caption, hashtags, CTA, link and media (public HTTPS image / video URLs).
 * Claude drafts it (MCP create_social_posts makes one suggestion per platform); a person with social.publish approves; apply = publish:
 * a SocialPost row + PublishSocialPostJob, or, when suggested_publish_at is in the future, only the row: `social:publish-due` sends it at
 * that time (a Facebook post is given to Facebook before it: `social:hand-over-facebook`). On a manual platform apply only records the row, for
 * a person to upload. There is no rollback: a live post is removed by a person on the platform itself. Optional target: the product or
 * category the post is about (a post is held back while that page is not live: SocialPublisher::blocked).
 */
class SocialContentSuggestionType extends AbstractSuggestionType
{
    public const PLATFORMS = ['instagram', 'facebook', 'tiktok'];

    public const FORMATS = ['post', 'story', 'reel', 'carousel', 'video'];

    protected array $targetModels = ['product' => Product::class, 'category' => Category::class];

    public function key(): SuggestionTypeKey
    {
        return SuggestionTypeKey::SOCIAL_CONTENT;
    }

    public function approvePermission(): ?string
    {
        return 'social.publish';
    }

    public function rules(?string $targetType = null): array
    {
        return $this->localeRules('caption', 2200, true) + [
            'payload' => ['required', 'array'],
            'payload.platform' => ['required', Rule::in(self::PLATFORMS)],
            'payload.format' => ['required', Rule::in(self::FORMATS)],
            'payload.hashtags' => ['nullable', 'array', 'max:30'], 'payload.hashtags.*' => ['string', 'max:60', 'regex:/^#?[\pL\pN_]+$/u'],
            'payload.cta' => ['nullable', 'string', 'max:200'],
            'payload.link' => ['nullable', 'url:https', 'max:500'],
            'payload.media' => ['nullable', 'array', 'max:'.config('social.max_media')], 'payload.media.*' => ['url:https', 'max:1000'],
            'payload.media_brief' => ['nullable', 'string', 'max:2000'],
            'payload.campaign' => ['nullable', 'string', 'max:120'],
            'payload.suggested_publish_at' => ['nullable', 'date'],
        ];
    }

    public function normalize(array $payload, ?string $targetType = null): array
    {
        $tags = array_values(array_unique(array_filter(array_map(fn ($h) => is_string($h) && trim($h, "# \t") !== '' ? '#'.trim($h, "# \t") : null, (array) ($payload['hashtags'] ?? [])))));
        $media = array_values(array_unique(array_filter(array_map(fn ($u) => is_string($u) && str_starts_with(trim($u), 'https://') ? trim($u) : null, (array) ($payload['media'] ?? [])))));

        return array_filter(['platform' => $payload['platform'] ?? null, 'format' => $payload['format'] ?? null, 'caption' => $this->plainLocales($payload['caption'] ?? null),
            'hashtags' => $tags, 'cta' => $this->plain($payload['cta'] ?? null, 200), 'link' => $this->plain($payload['link'] ?? null, 500), 'media' => $media,
            'media_brief' => $this->plain($payload['media_brief'] ?? null, 2000), 'campaign' => $this->plain($payload['campaign'] ?? null, 120),
            'suggested_publish_at' => $this->dt($payload['suggested_publish_at'] ?? null)], fn ($v) => $v !== null && $v !== []);
    }

    /** What each platform accepts (checked again at approve / apply). */
    public function check(array $payload, ?Model $target, ?MarketingSuggestion $s = null): array
    {
        $platform = $payload['platform'] ?? null;
        $format = $payload['format'] ?? 'post';
        $media = (array) ($payload['media'] ?? []);
        $videos = count(array_filter($media, [SocialPublisher::class, 'isVideo']));
        $e = fn (string $k) => __('marketing.social.rules.'.$k);
        $errors = [];

        if (! ($payload['caption'] ?? [])) {
            $errors['payload.caption'] = __('validation.required', ['attribute' => $this->label('caption')]);
        }
        if ($platform === 'instagram') {
            match (true) {
                ! $media => $errors['payload.media'] = $e('instagram_media'),
                $format === 'story' && count($media) !== 1 => $errors['payload.media'] = $e('one_media'),
                in_array($format, ['reel', 'video'], true) && (count($media) !== 1 || $videos !== 1) => $errors['payload.media'] = $e('one_video'),
                $format === 'carousel' && count($media) < 2 => $errors['payload.media'] = $e('carousel'),
                default => null,
            };
        } elseif ($platform === 'tiktok') {
            match (true) {
                ! $media => $errors['payload.media'] = $e('tiktok_media'),
                $videos > 0 && count($media) !== 1 => $errors['payload.media'] = $e('one_video'),
                default => null,
            };
        } elseif ($platform === 'facebook' && $videos > 1) {
            $errors['payload.media'] = $e('one_video');
        } elseif ($platform === 'facebook' && $videos && count($media) > 1) {
            $errors['payload.media'] = $e('no_mix');
        }
        $account = SocialAccount::for((string) $platform);
        $warnings = $account->isConnected() || $account->isManual() ? [] : [__('marketing.social.errors.not_connected', ['platform' => $platform])];

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    public function snapshot(?Model $target, array $payload): ?array
    {
        return null;
    }

    public function apply(MarketingSuggestion $s, ?Model $target, array $options, ?int $adminId): ApplyResult
    {
        $p = (array) $s->payload;
        $this->ensure($this->check($p, $target, $s));
        $account = SocialAccount::for($p['platform']);
        $at = isset($p['suggested_publish_at']) ? CarbonImmutable::parse($p['suggested_publish_at']) : null;
        // no time, or one that has passed, means publish now, except on a manual platform: there the post is only recorded, for a person to upload
        $at = $account->isManual() ? $at ?? now() : ($at?->isFuture() ? $at : null);
        // a post for later is checked against its account when its time comes (the account may be connected by then)
        if (! $at && ! $account->isConnected()) {
            throw SuggestionException::make('social_not_connected', 409, ['platform' => $p['platform']]);
        }
        $post = SocialPost::query()->firstOrCreate(['suggestion_id' => $s->id], ['platform' => $p['platform'], 'status' => 'queued', 'scheduled_at' => $at, 'requested_by' => $adminId]);
        if (! $at) {
            PublishSocialPostJob::dispatch($post->id)->afterCommit();
        }

        return new ApplyResult(['published' => false], ['social_post_id' => $post->id, 'platform' => $post->platform, 'scheduled_at' => $at?->toDateTimeString()],
            'social_post', $post->id, [__('marketing.social.queued')]);
    }

    public function compare(MarketingSuggestion $s, ?Model $target): array
    {
        return collect((array) $s->payload)->map(fn ($v, $k) => $this->row($k, null, $v))->values()->all();
    }

    public function editFields(?string $targetType = null): array
    {
        return [
            $this->field('payload.platform', 'select', null, ['options' => self::PLATFORMS]),
            $this->field('payload.format', 'select', null, ['options' => self::FORMATS]),
            $this->field('payload.caption', 'locales-textarea'),
            $this->field('payload.hashtags', 'list'),
            $this->field('payload.cta', 'text'),
            $this->field('payload.link', 'text', null, ['dir' => 'ltr']),
            $this->field('payload.media', 'list', null, ['dir' => 'ltr']),
            $this->field('payload.media_brief', 'textarea'),
            $this->field('payload.campaign', 'text'),
            $this->field('payload.suggested_publish_at', 'datetime'),
        ];
    }
}
