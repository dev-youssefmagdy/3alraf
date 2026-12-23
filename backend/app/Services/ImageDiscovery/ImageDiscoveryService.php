<?php

namespace App\Services\ImageDiscovery;

use App\DTOs\ImagePickerImportData;
use App\Jobs\DiscoverProductImagesJob;
use App\Models\Admin;
use App\Models\Image;
use App\Models\ImageDiscovery;
use App\Models\ImageDiscoveryCandidate;
use App\Models\Product;
use App\Services\ImagePicker\ImagePickerService;
use App\Services\ImagePicker\ImagePickerUnavailableException;
use App\Services\Llm\FreeLlmClient;
use App\Services\Llm\LlmUnavailableException;
use App\Services\ProductAi\ProductIdentifier;
use App\Services\ProductAi\WebSearchService;
use App\Services\ProductService;
use App\Support\Http\SafeImageFetcher;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Admin → Products → Image discovery (docs/IMAGE_DISCOVERY.md). A run is a chain of short queue jobs (each under the worker timeout):
 * identify → search (one per query) → score (one per picture) → judge (one per top picture) → finish. The run only fills the candidates
 * table; the product changes only in apply(), which a person calls, and restore() puts the original image back.
 */
class ImageDiscoveryService
{
    /** Same request headers as the image picker's import, so a picture that could be scored can also be imported. */
    private const HEADERS = ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
        'Accept' => 'image/webp,image/png,image/jpeg,image/avif,image/*;q=0.8'];

    public function __construct(private ImagePickerService $picker, private ProductIdentifier $identifier, private ImageScorer $scorer,
        private SafeImageFetcher $fetcher, private ProductService $products, private FreeLlmClient $llm) {}

    // ------------------------------------------------------------------ run

    /**
     * Start a run. With $rows (pictures an agent found by reverse image search) the web search is skipped and only those are scored.
     *
     * @param  list<array{image_url:string,page_url?:?string,title?:?string,thumbnail_url?:?string,origin?:string}>  $rows
     */
    public function start(Product $product, ?int $adminId, array $rows = []): ImageDiscovery
    {
        if ($rows === [] && ($open = ImageDiscovery::query()->where('product_id', $product->id)->whereIn('status', ImageDiscovery::OPEN)
            ->where('created_at', '>', now()->subMinutes(15))->latest('id')->first())) {
            return $open; // a second click while a run is going on
        }
        $discovery = ImageDiscovery::create(['product_id' => $product->id, 'admin_id' => $adminId, 'status' => 'pending']);
        if ($rows !== []) {
            $this->addRows($discovery, $rows);
        }
        DiscoverProductImagesJob::dispatch($discovery->id, $rows === [] ? 'identify' : 'collect');

        return $discovery;
    }

    /**
     * One step of the run. Returns the steps to queue after it, in order.
     *
     * @return list<array{0:string,1:mixed}>
     */
    public function step(ImageDiscovery $d, string $step, mixed $arg = null): array
    {
        return match ($step) {
            'identify' => $this->identify($d),
            'search' => $this->search($d, (string) $arg),
            'collect' => [...$d->candidates()->whereNull('scores')->pluck('id')->map(fn ($id) => ['score', (int) $id])->all(), ['rank', null]],
            'score' => $this->score($d, (int) $arg),
            'rank' => $this->rank($d),
            'judge' => $this->judge($d, (int) $arg),
            'finish' => $this->finish($d),
            default => throw new InvalidArgumentException("unknown step $step"),
        };
    }

    private function identify(ImageDiscovery $d): array
    {
        $d->update(['status' => 'running']);
        $product = $d->product;
        $current = ProductIdentifier::storedImage($product);
        $found = null;
        if ($current === null) {
            $d->note('no_current_image');
        } elseif ($this->llm->configured()) {
            try {
                $found = $this->identifier->identify($current);
            } catch (LlmUnavailableException|InvalidArgumentException) {
                $d->note('identify_failed');
            }
        }
        $queries = array_slice(array_values(array_unique(array_filter([...array_slice($found['search_queries'] ?? [], 0, 2), $this->picker->query($product)]))),
            0, (int) config('image_discovery.max_queries', 3));
        $d->update(['identification' => $found ? Arr::only($found, ['brand', 'name', 'model', 'size']) : null, 'queries' => $queries]);

        return [...array_map(fn (string $q) => ['search', $q], $queries), ['collect', null]];
    }

    private function search(ImageDiscovery $d, string $query): array
    {
        try {
            $this->addRows($d, array_map(fn (array $r) => ['image_url' => $r['image'], 'thumbnail_url' => $r['thumbnail'], 'page_url' => $r['page'],
                'title' => $r['title'], 'origin' => $r['engine'] ?: 'bing'], $this->picker->search($query)['results']));
        } catch (ImagePickerUnavailableException) {
            $d->note('search_failed');
        }

        return [];
    }

    /** Unscored candidate rows, de-duplicated by picture address and capped at image_discovery.max_candidates per run. */
    private function addRows(ImageDiscovery $d, array $rows): void
    {
        $room = (int) config('image_discovery.max_candidates', 24) - $d->candidates()->count();
        foreach ($rows as $r) {
            $url = WebSearchService::url($r['image_url'] ?? null);
            if ($room <= 0 || ! $url) {
                continue;
            }
            $page = WebSearchService::url($r['page_url'] ?? null);
            $created = ImageDiscoveryCandidate::query()->firstOrCreate(['image_discovery_id' => $d->id, 'url_hash' => sha1($url)], [
                'image_url' => $url, 'thumbnail_url' => WebSearchService::url($r['thumbnail_url'] ?? null), 'page_url' => $page,
                'title' => WebSearchService::clean($r['title'] ?? '', 300) ?: null, 'source' => WebSearchService::domain($page ?? $url),
                'origin' => mb_substr((string) ($r['origin'] ?? 'other'), 0, 20), 'license' => ImageScorer::license($url, $page),
            ]);
            $room -= $created->wasRecentlyCreated ? 1 : 0;
        }
    }

    /** Download and measure one picture. A picture that cannot be downloaded or read, or is too small, is dropped. */
    private function score(ImageDiscovery $d, int $candidateId): array
    {
        if (! ($c = $d->candidates()->find($candidateId))) {
            return [];
        }
        $bytes = $this->download($c);
        $current = ProductIdentifier::storedImage($d->product);
        $measure = $bytes === null ? null : ImageScorer::measure($bytes);
        if ($measure === null || min($measure['width'], $measure['height']) < (int) config('image_discovery.min_side', 500)) {
            $c->delete();

            return [];
        }
        $similarity = null;
        if ($current !== null) {
            $mine = Cache::remember("image_discovery:{$d->id}:vector", now()->addHours(2), fn () => $this->scorer->embedding($current) ?? false);
            $theirs = $mine ? $this->scorer->embedding($bytes) : null;
            $similarity = $mine && $theirs ? ImageScorer::cosine($mine, $theirs) : null;
            if (! $mine) {
                Cache::forget("image_discovery:{$d->id}:vector"); // the embedder may be back for the next picture
                $d->note('embedder_down');
            }
        }
        [$scores, $total] = ImageScorer::total($measure, $similarity, null);
        $c->update(['width' => $measure['width'], 'height' => $measure['height'], 'similarity' => $similarity, 'scores' => $scores, 'score' => $total]);

        return [];
    }

    private function rank(ImageDiscovery $d): array
    {
        $top = (int) config('image_discovery.judge_top', 6);
        if ($top < 1 || ! $this->llm->configured() || ProductIdentifier::storedImage($d->product) === null) {
            return [['finish', null]];
        }

        return [...$d->candidates()->whereNotNull('scores')->orderByDesc('similarity')->orderByDesc('score')->limit($top)->pluck('id')
            ->map(fn ($id) => ['judge', (int) $id])->all(), ['finish', null]];
    }

    private function judge(ImageDiscovery $d, int $candidateId): array
    {
        $c = $d->candidates()->find($candidateId);
        $current = ProductIdentifier::storedImage($d->product);
        $bytes = $c ? $this->download($c) : null;
        if ($bytes === null || $current === null || ! ($measure = ImageScorer::measure($bytes))) {
            return [];
        }
        if (! ($verdict = $this->scorer->judge($current, $bytes))) {
            $d->note('judge_failed');

            return [];
        }
        [$scores, $total] = ImageScorer::total($measure, $c->similarity, $verdict);
        $c->update(['scores' => $scores, 'score' => $total, 'license' => ImageScorer::license($c->image_url, $c->page_url, $verdict['watermark'])]);

        return [];
    }

    private function finish(ImageDiscovery $d): array
    {
        $d->candidates()->whereNull('scores')->delete();
        $d->update(['status' => 'done']);

        return [];
    }

    private function download(ImageDiscoveryCandidate $c): ?string
    {
        try {
            return $this->fetcher->fetch($c->image_url, (int) config('image_picker.download_max_bytes'),
                $c->page_url ? [...self::HEADERS, 'Referer' => $c->page_url] : self::HEADERS);
        } catch (RuntimeException) {
            return null;
        }
    }

    // ------------------------------------------------------------------ apply / restore (only ever called by a person)

    /**
     * Make the candidate the product's main image. The image it replaces is detached but its files stay, and its rows are kept on the
     * candidate so restore() can put it back. Imported through the image picker: SSRF-safe download + the normal upload pipeline.
     *
     * @throws ValidationException
     */
    public function apply(ImageDiscoveryCandidate $c, ?int $adminId, bool $rightsConfirmed): Image
    {
        if ($c->license === 'restricted') {
            throw ValidationException::withMessages(['candidate' => __('image_discovery.errors.restricted')]);
        }
        if ($c->license !== 'trusted' && ! $rightsConfirmed) {
            throw ValidationException::withMessages(['rights_confirmed' => __('image_discovery.errors.rights_required')]);
        }
        if ($c->isLive()) {
            throw ValidationException::withMessages(['candidate' => __('image_discovery.errors.already_applied')]);
        }
        $product = $c->discovery->product;
        $old = $product->images()->first();
        // no thumbnail fallback: the picture that goes live must be the one that was scored and previewed
        $image = $this->picker->import($product, new ImagePickerImportData($c->image_url, $c->page_url, $c->title, 'main'), $adminId);
        DB::transaction(function () use ($c, $product, $old, $image, $adminId) {
            $c->update(['applied_at' => now(), 'applied_by' => $adminId, 'applied_image_id' => $image->id, 'restored_at' => null,
                'backup' => $old ? $this->products->detachImages($product, [$old->id]) : []]);
        });
        activity('image_discovery')->causedBy($adminId ? Admin::find($adminId) : null)->performedOn($product)
            ->withProperties(['candidate_id' => $c->id, 'image_id' => $image->id, 'replaced' => $c->backup, 'source_image' => $c->image_url,
                'source_page' => $c->page_url, 'license' => $c->license, 'rights_confirmed' => $rightsConfirmed, 'score' => $c->score])
            ->log('image_discovery.applied');

        return $image;
    }

    /** Put the replaced image back as the main image and remove the applied one. @throws ValidationException */
    public function restore(ImageDiscoveryCandidate $c, ?int $adminId): void
    {
        $product = $c->discovery->product;
        if (! $c->isLive() || ! $product->images()->whereKey($c->applied_image_id)->exists()) {
            throw ValidationException::withMessages(['candidate' => __('image_discovery.errors.cannot_restore')]);
        }
        DB::transaction(function () use ($c, $product) {
            $this->products->restoreImages($product, (array) $c->backup);
            if ($original = $product->images()->where('path', $c->backup[0]['path'] ?? '')->first()) {
                $this->products->setMainImage($product, $original->id);
            }
            $this->products->removeImages($product, [$c->applied_image_id]);
            $c->update(['restored_at' => now()]);
        });
        activity('image_discovery')->causedBy($adminId ? Admin::find($adminId) : null)->performedOn($product)
            ->withProperties(['candidate_id' => $c->id, 'restored' => $c->backup])->log('image_discovery.restored');
    }
}
