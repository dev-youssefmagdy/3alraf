<?php

namespace App\Http\Controllers\Api\Marketing;

use App\Http\Controllers\Controller;
use App\Services\Marketing\PurchasePhotoIntake;
use App\Services\Marketing\Suggestions\SuggestionActor;
use App\Services\Marketing\Suggestions\SuggestionException;
use App\Services\Marketing\Suggestions\SuggestionImages;
use App\Support\Marketing\MarketingResponse as R;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;

/**
 * Purchase order from product photos (PurchasePhotoIntake). Nothing here touches stock or creates a purchase order: it only fills the active
 * `purchase_order` suggestion, which a person approves in the Suggestions Center (it then becomes a DRAFT purchase order).
 *   GET  purchase-photos            (marketing:read)                    the active suggestion: photos, uncounted ones, lines so far
 *   GET  purchase-photos/{capture}  (marketing:read)                    one photo, scaled down, as base64 (so Claude can look at it and count)
 *   POST purchase-photos            (suggestions:write:purchase_order)  multipart: photo? (file), capture_id?, items? (JSON list), note?
 */
class PurchasePhotoController extends Controller
{
    /** Longest side sent to Claude: enough to read labels, small enough for a tool result. */
    private const VIEW_PX = 1568;

    public function __construct(private PurchasePhotoIntake $intake, private SuggestionImages $images) {}

    public function show(): JsonResponse
    {
        $s = $this->intake->active();

        return R::ok($s ? $this->intake->present($s) : null);
    }

    public function photo(string $capture): JsonResponse
    {
        $image = collect((array) ($this->intake->active()?->payload['captures'] ?? []))->firstWhere('id', $capture)['image'] ?? null;
        if (! $image || ! $this->images->exists($image)) {
            return R::error(404, 'not_found');
        }
        $jpeg = (new ImageManager(new Driver))->decodeBinary(SuggestionImages::disk()->get($this->images->path($image['sha256'], $image['mime'])))
            ->scaleDown(self::VIEW_PX, self::VIEW_PX)->encodeUsingFormat(Format::JPEG, quality: 80);

        return R::ok(['capture_id' => $capture, 'mime' => 'image/jpeg', 'data_base64' => base64_encode((string) $jpeg)]);
    }

    public function store(Request $r): JsonResponse
    {
        $items = $r->input('items');
        is_string($items) && $r->merge(['items' => json_decode($items, true)]);   // multipart sends the list as JSON text
        $v = validator($r->all(), [
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,avif', 'max:'.(int) ceil((int) config('images.max_source_bytes') / 1024)],
            'capture_id' => ['nullable', 'string', 'regex:/^[a-z0-9]{6,16}$/'],
            'items' => ['nullable', 'array', 'max:200'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.variant_id' => ['nullable', 'integer', 'min:0'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($v->fails()) {
            return R::error(422, 'validation_failed', (string) $v->errors()->first(), $v->errors()->toArray());
        }
        try {
            [$s, $capture, $warnings] = $this->intake->add(SuggestionActor::token($r->attributes->get('marketing_token')), $r->file('photo')?->getRealPath(),
                $r->input('capture_id'), $r->has('items') ? (array) $r->input('items') : null, $r->input('note'));
        } catch (SuggestionException $e) {
            return R::error($e->status, $e->errorCode, $e->getMessage(), $e->errors ?: null, $e->data ?: null);
        }

        return R::ok(['capture_id' => $capture] + $this->intake->present($s->fresh()), array_map(fn ($w) => R::warning('suggestion', $w), $warnings), [], 201);
    }
}
