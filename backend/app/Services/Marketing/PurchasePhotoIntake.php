<?php

namespace App\Services\Marketing;

use App\DTOs\Marketing\SuggestionEditData;
use App\DTOs\Marketing\SuggestionInput;
use App\Enums\Marketing\SuggestionStatus as S;
use App\Enums\Marketing\SuggestionTypeKey;
use App\Models\MarketingSuggestion;
use App\Services\Marketing\Suggestions\SuggestionActor;
use App\Services\Marketing\Suggestions\SuggestionEngine;
use App\Services\Marketing\Suggestions\SuggestionException;
use App\Services\Marketing\Suggestions\SuggestionImages;
use App\Services\Marketing\Suggestions\Types\PurchaseOrderSuggestionType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Product photos → the ACTIVE purchase-order suggestion. Active = the newest `purchase_order` suggestion nobody approved yet (pending, under
 * review or edited): every photo and every count goes into it. Once it is approved (it then becomes a draft purchase order), rejected or
 * archived, the next photo starts a new suggestion. Photos come from the marketer panel (camera) or from Claude (MCP); counts come from Claude.
 */
class PurchasePhotoIntake
{
    private const ACTIVE = [S::PENDING, S::UNDER_REVIEW, S::EDITED];

    public function __construct(private SuggestionEngine $engine, private SuggestionImages $images) {}

    public function active(): ?MarketingSuggestion
    {
        return MarketingSuggestion::query()->where('type', SuggestionTypeKey::PURCHASE_ORDER->value)
            ->whereIn('status', array_map(fn (S $s) => $s->value, self::ACTIVE))->latest('id')->first();
    }

    /**
     * Add a photo (optionally already counted), or save the count of a photo that is already there ($captureId).
     *
     * @param  list<array{product_id:int, variant_id?:int, quantity:int, unit_cost?:mixed}>|null  $items  null = leave the count as it is
     * @return array{0: MarketingSuggestion, 1: string, 2: list<string>} suggestion, capture id, warnings
     */
    public function add(SuggestionActor $actor, ?string $photoPath, ?string $captureId, ?array $items, ?string $note = null): array
    {
        $image = null;
        if ($photoPath !== null) {
            $image = $this->images->stageFile($photoPath);
            if (isset($image['error'])) {
                throw SuggestionException::validation(['photo' => __('marketing.suggestions.image_errors.'.$image['error'])]);
            }
        }
        if ($image === null && $captureId === null && ! $items) {
            throw SuggestionException::validation(['photo' => __('marketing.suggestions.errors.po_nothing_sent')]);
        }

        // one writer at a time: two photos sent together must both land in the same suggestion
        return Cache::lock('purchase-photo-intake', 30)->block(15, function () use ($actor, $image, $captureId, $items, $note) {
            $s = $this->active();
            $captures = array_values((array) ($s?->payload['captures'] ?? []));
            // the same file sent twice (a retry) is the same photo, never a second count
            $captureId ??= $image ? (collect($captures)->firstWhere('image.sha256', $image['sha256'])['id'] ?? null) : null;
            $n = $captureId !== null ? array_search($captureId, array_column($captures, 'id'), true) : false;
            if ($captureId !== null && $n === false && $image === null) {
                throw SuggestionException::validation(['capture_id' => __('marketing.suggestions.errors.po_capture_missing')]);
            }
            if ($n === false) {
                if (count($captures) >= PurchaseOrderSuggestionType::MAX_CAPTURES) {
                    throw SuggestionException::validation(['photo' => __('marketing.suggestions.errors.po_too_many', ['max' => PurchaseOrderSuggestionType::MAX_CAPTURES])]);
                }
                $captureId = Str::lower(Str::random(10));
                $captures[] = ['id' => $captureId, 'at' => now()->format('Y-m-d H:i:s')] + ($image ? ['image' => ['url' => $image['url']]] : []);
                $n = count($captures) - 1;
            }
            $items !== null && $captures[$n]['items'] = $items;
            $note !== null && $captures[$n]['note'] = $note;
            $payload = ['captures' => $captures] + array_intersect_key((array) ($s?->payload ?? []), ['note' => 1]);

            if (! $s) {
                [$s, $warnings] = $this->engine->create(SuggestionInput::fromArray(SuggestionTypeKey::PURCHASE_ORDER->value, [
                    'title' => __('marketing.suggestions.purchase.title', ['date' => now()->format('Y-m-d H:i')]), 'payload' => $payload,
                    'source_meta' => ['run_id' => 'purchase-photos'],
                ], $actor->isToken() ? 'mcp' : 'panel'), $actor);

                return [$s, $captureId, $warnings];
            }
            // a token may only edit its own pending draft; the active suggestion stays open to every photo until a person approves it
            $editor = $actor->isToken() && (! in_array($s->status, [S::PENDING, S::EDITED], true) || (int) $s->created_by_token_id !== (int) $actor->id) ? SuggestionActor::system() : $actor;
            [$s, $warnings] = $this->engine->update($s, SuggestionEditData::fromArray(['payload' => $payload, 'note' => $items !== null ? 'photo count' : 'photo']), $editor);

            return [$s, $captureId, $warnings];
        });
    }

    /** The active suggestion as the API / MCP sees it: photos, which are still uncounted, and the order lines so far. */
    public function present(MarketingSuggestion $s): array
    {
        $captures = array_map(fn ($c) => ['id' => $c['id'], 'at' => $c['at'] ?? null, 'has_photo' => isset($c['image']['sha256']), 'counted' => ! empty($c['items']),
            'note' => $c['note'] ?? null, 'items' => $c['items'] ?? []], (array) ($s->payload['captures'] ?? []));

        return ['id' => $s->id, 'status' => $s->status->value, 'title' => $s->title, 'review_url' => rtrim((string) config('app.url'), '/').'/marketer/suggestions/'.$s->id,
            'photos' => count($captures), 'uncounted' => count(array_filter($captures, fn ($c) => ! $c['counted'])), 'captures' => $captures,
            'lines' => $this->engine->registry()->get(SuggestionTypeKey::PURCHASE_ORDER)->describe((array) $s->payload)];
    }
}
