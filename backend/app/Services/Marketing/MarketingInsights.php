<?php

namespace App\Services\Marketing;

use App\DTOs\Marketing\MarketingQuery;
use App\Enums\ReviewStatus;
use App\Models\DiscountCode;
use App\Models\FlashSale;
use App\Models\MarketingMemory;
use App\Models\MarketingSuggestion;
use App\Models\OrderReturn;
use App\Models\Review;
use App\Services\GiftFinder\GiftFinderInsights;
use App\Support\Marketing\MarketingResponse as R;
use App\Support\Marketing\StoreText;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AI department, phase 4: customer insights, social publishing figures, campaigns and the content calendar.
 * Read-only aggregates. No customer name, phone, address or order number ever leaves this class.
 */
class MarketingInsights
{
    public function __construct(private GiftFinderInsights $occasions) {}

    /** Reviews, return reasons and support conversations of the range, as counts only. */
    public function customerInsights(MarketingQuery $q): array
    {
        [$from, $to] = $this->bounds($q->from, $q->to);
        $reviews = Review::query()->whereBetween('created_at', [$from, $to]);
        $byRating = (clone $reviews)->selectRaw('rating, count(*) as n')->groupBy('rating')->pluck('n', 'rating');
        $total = (int) $byRating->sum();
        $lowest = (clone $reviews)->where('status', ReviewStatus::APPROVED)->selectRaw('product_id, count(*) as n, avg(rating) as average')
            ->groupBy('product_id')->having('n', '>=', 2)->orderBy('average')->orderBy('product_id')->limit(10)->with('product:id,name,slug')->get();
        $warnings = [];

        $support = null;
        if (Schema::hasTable('support_conversations')) {
            $conversations = DB::table('support_conversations')->whereBetween('created_at', [$from, $to]);
            $support = ['conversations' => (clone $conversations)->count(),
                'by_intent' => (clone $conversations)->selectRaw("coalesce(intent, 'unclassified') as k, count(*) as n")->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all(),
                'by_platform' => (clone $conversations)->selectRaw('platform as k, count(*) as n')->groupBy('k')->pluck('n', 'k')->all()];
        } else {
            $warnings[] = R::warning('missing_data', 'The support inbox is not installed yet: customer questions are not counted.', ['field' => 'support']);
        }
        $returns = OrderReturn::query()->whereBetween('created_at', [$from, $to]);

        return ['data' => [
            'reviews' => ['total' => $total, 'average_rating' => $total ? round($byRating->map(fn ($n, $rating) => $n * $rating)->sum() / $total, 2) : null,
                'by_rating' => collect(range(5, 1))->mapWithKeys(fn ($r) => [$r => (int) ($byRating[$r] ?? 0)])->all(),
                'by_status' => (clone $reviews)->selectRaw('status as k, count(*) as n')->groupBy('k')->pluck('n', 'k')->all(),
                'lowest_rated_products' => $lowest->map(fn ($r) => ['product_id' => $r->product_id, 'name' => $r->product ? StoreText::names($r->product) : null,
                    'reviews' => (int) $r->n, 'average_rating' => round((float) $r->average, 2)])->all()],
            'returns' => ['total' => (clone $returns)->count(),
                'by_reason' => (clone $returns)->selectRaw("coalesce(reason_code, 'other') as k, count(*) as n")->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all()],
            'support' => $support,
        ], 'warnings' => $warnings];
    }

    /**
     * Review texts without the customer: rating, text, product, date. Phone numbers and e-mail addresses typed inside a review are masked.
     *
     * @param  array{product_id?:?int,max_rating?:?int}  $f
     */
    public function reviews(MarketingQuery $q, array $f): LengthAwarePaginator
    {
        [$from, $to] = $this->bounds($q->from, $q->to);

        return Review::query()->with('product:id,name,slug')->where('status', ReviewStatus::APPROVED)->whereBetween('created_at', [$from, $to])
            ->when($f['product_id'] ?? null, fn ($w, $v) => $w->where('product_id', $v))
            ->when($f['max_rating'] ?? null, fn ($w, $v) => $w->where('rating', '<=', $v))
            ->latest('id')->paginate($q->perPage, ['*'], 'page', $q->page);
    }

    /** @return array<string,mixed> */
    public function reviewRow(Review $r): array
    {
        return ['product_id' => $r->product_id, 'product' => $r->product ? StoreText::names($r->product) : null, 'rating' => $r->rating,
            'text' => self::mask((string) $r->body), 'date' => $r->created_at->toDateString()];
    }

    /** Masks e-mail addresses and digit runs long enough to be a phone or order number. */
    public static function mask(string $text): string
    {
        return preg_replace(['/[\w.+-]+@[\w-]+\.[\w.-]+/u', '/\+?[\d٠-٩](?:[\s-]?[\d٠-٩]){6,}/u'], '[removed]', $text) ?? '';
    }

    /**
     * What was published and what failed, per platform, in the range, with the engagement `social:refresh-metrics` last read
     * (Facebook, Instagram). A figure the platform did not give is absent or null, never estimated.
     */
    public function socialAnalytics(MarketingQuery $q): array
    {
        if (! Schema::hasTable('social_posts')) {
            return ['data' => ['posts' => 0, 'by_platform' => [], 'recent' => [], 'engagement' => null], 'warnings' => [R::warning('missing_data', 'Social publishing is not installed yet.', ['field' => 'social_posts'])]];
        }
        [$from, $to] = $this->bounds($q->from, $q->to);
        $posts = DB::table('social_posts')->whereBetween('social_posts.created_at', [$from, $to]);
        $byPlatform = [];
        foreach ((clone $posts)->selectRaw('platform, status, count(*) as n')->groupBy('platform', 'status')->get() as $row) {
            $byPlatform[$row->platform][$row->status] = (int) $row->n;
        }
        $recent = (clone $posts)->join('marketing_suggestions as s', 's.id', '=', 'social_posts.suggestion_id')->orderByDesc('social_posts.id')->limit(25)
            ->get(['social_posts.id', 'social_posts.platform', 'social_posts.status', 'social_posts.permalink', 'social_posts.published_at', 'social_posts.error', 's.id as suggestion_id', 's.title']);

        $metrics = Schema::hasTable('social_post_metrics')
            ? DB::table('social_post_metrics')->whereIn('social_post_id', (clone $posts)->pluck('social_posts.id'))->pluck('metrics', 'social_post_id')->map(fn ($m) => (array) json_decode($m, true))
            : collect();

        return ['data' => ['posts' => (clone $posts)->count(), 'by_platform' => $byPlatform,
            'recent' => $recent->map(fn ($p) => ['suggestion_id' => $p->suggestion_id, 'title' => $p->title, 'platform' => $p->platform, 'status' => $p->status,
                'permalink' => $p->permalink, 'published_at' => $p->published_at, 'error' => $p->error, 'metrics' => $metrics[$p->id] ?? null])->all(),
            'engagement' => $metrics->isEmpty() ? null : ['posts_measured' => $metrics->count()]
                + collect(['likes', 'comments', 'shares', 'reach', 'saved'])->mapWithKeys(fn ($k) => [$k => $metrics->sum(fn ($m) => (int) ($m[$k] ?? 0))])->all(),
        ], 'warnings' => $metrics->isEmpty()
            ? [R::warning('missing_data', 'No engagement figures have been read yet (Facebook and Instagram only, once a day; TikTok is not supported): engagement is null.', ['field' => 'engagement'])]
            : [R::warning('partial_data', 'Engagement covers Facebook and Instagram posts only, as last read from the platforms; a missing figure means the platform did not give it.')]];
    }

    /**
     * Campaign briefs of the range with the social posts drafted under the same campaign name: how many are pending, approved,
     * published or rejected, and the notes people left when rejecting.
     */
    public function campaigns(MarketingQuery $q): array
    {
        $briefs = MarketingMemory::query()->whereNull('archived_at')->where('kind', 'campaign_brief')
            ->whereDate('occurred_on', '>=', $q->from)->whereDate('occurred_on', '<=', $q->to)->latest('occurred_on')->latest('id')->get();
        $rows = [];
        foreach ($briefs as $b) {
            $posts = MarketingSuggestion::query()->where('type', 'social_content')->where('payload->campaign', $b->title)->with(['approvals' => fn ($a) => $a->where('decision', 'rejected')])->get();
            $rows[] = ['id' => $b->id, 'name' => $b->title, 'date' => $b->occurred_on->toDateString(), 'summary' => $b->body, 'brief' => $b->data,
                'posts' => ['total' => $posts->count(), 'by_status' => $posts->countBy(fn ($s) => $s->status instanceof \BackedEnum ? $s->status->value : (string) $s->status)->all()],
                'rejection_notes' => $posts->flatMap(fn ($s) => $s->approvals->pluck('note'))->filter()->values()->all()];
        }

        return ['data' => $rows, 'warnings' => []];
    }

    /**
     * Everything dated between two days, oldest first: occasions, planned and published social posts, flash sales and coupons starting or
     * ending, and content calendar notes from business memory.
     *
     * @return list<array{date:string,type:string,title:mixed,status:?string,platform:?string,ref:?int}>
     */
    public function calendar(string $from, string $to): array
    {
        [$start, $end] = $this->bounds($from, $to);
        $item = fn (string $date, string $type, mixed $title, ?string $status = null, ?string $platform = null, ?int $ref = null) => compact('date', 'type', 'title', 'status', 'platform', 'ref');
        $items = [];

        $days = max(1, (int) now()->startOfDay()->diffInDays($end, false) + 1);
        foreach ($this->occasions->upcomingOccasions($days) as $o) {
            if ($o['date'] >= $from && $o['date'] <= $to) {
                $items[] = $item($o['date'], 'occasion', ['ar' => __('gift_finder.occasions.'.$o['key'], [], 'ar'), 'en' => __('gift_finder.occasions.'.$o['key'], [], 'en')], ! empty($o['approximate']) ? 'approximate' : null);
            }
        }
        foreach (MarketingMemory::query()->whereNull('archived_at')->where('kind', 'content_calendar')->whereDate('occurred_on', '>=', $from)->whereDate('occurred_on', '<=', $to)->get() as $m) {
            $items[] = $item($m->occurred_on->toDateString(), 'note', $m->title, null, null, $m->id);
        }
        // shortcut: only posts drafted in the 180 days before the window are looked at; widen it if posts are planned further ahead than that.
        $drafts = MarketingSuggestion::query()->where('type', 'social_content')->whereNotIn('status', ['rejected', 'archived', 'expired'])
            ->where('created_at', '>=', $start->subDays(180))->get(['id', 'title', 'status', 'payload']);
        $published = Schema::hasTable('social_posts')
            ? DB::table('social_posts')->whereIn('suggestion_id', $drafts->pluck('id'))->get(['suggestion_id', 'status', 'scheduled_at', 'published_at'])->keyBy('suggestion_id') : collect();
        foreach ($drafts as $s) {
            $post = $published->get($s->id);
            $at = $post?->published_at ?? $post?->scheduled_at ?? data_get($s->payload, 'suggested_publish_at');
            $day = $at ? CarbonImmutable::parse($at)->toDateString() : null;
            if ($day !== null && $day >= $from && $day <= $to) {
                $items[] = $item($day, 'social_post', $s->title, $post?->status ?? ($s->status instanceof \BackedEnum ? $s->status->value : (string) $s->status), data_get($s->payload, 'platform'), $s->id);
            }
        }
        foreach ([[FlashSale::class, 'flash_sale', 'name'], [DiscountCode::class, 'coupon', 'code']] as [$model, $type, $name]) {
            foreach ($model::query()->where(fn ($w) => $w->whereBetween('starts_at', [$start, $end])->orWhereBetween('ends_at', [$start, $end]))->get() as $row) {
                foreach (['starts_at' => 'start', 'ends_at' => 'end'] as $column => $edge) {
                    $day = $row->{$column} ? CarbonImmutable::parse($row->{$column})->toDateString() : null;
                    if ($day !== null && $day >= $from && $day <= $to) {
                        $items[] = $item($day, $type.'_'.$edge, $row->{$name}, $row->is_active ? 'active' : 'inactive', null, $row->id);
                    }
                }
            }
        }
        usort($items, fn ($a, $b) => [$a['date'], $a['type'], $a['ref']] <=> [$b['date'], $b['type'], $b['ref']]);

        return $items;
    }

    /** @return array{0:CarbonImmutable,1:CarbonImmutable} */
    private function bounds(string $from, string $to): array
    {
        return [CarbonImmutable::parse($from)->startOfDay(), CarbonImmutable::parse($to)->endOfDay()];
    }
}
