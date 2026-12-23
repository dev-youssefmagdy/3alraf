<?php

namespace App\Http\Controllers\Marketer;

use App\Http\Controllers\Controller;
use App\Services\Marketing\PurchasePhotoIntake;
use App\Services\Marketing\Suggestions\SuggestionActor;
use App\Services\Marketing\Suggestions\SuggestionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Marketer panel → purchase suggestions: photos taken with the phone camera go into the active purchase-order suggestion; Claude counts them later (MCP). */
class PurchasePhotoController extends Controller
{
    public function store(Request $r, PurchasePhotoIntake $intake): JsonResponse
    {
        $r->validate(['photos' => ['required', 'array', 'min:1', 'max:10'],
            'photos.*' => ['file', 'mimes:jpg,jpeg,png,webp,avif', 'max:'.(int) ceil((int) config('images.max_source_bytes') / 1024)]]);
        try {
            foreach ($r->file('photos') as $photo) {
                [$s] = $intake->add(SuggestionActor::marketer($r->user('marketer')), $photo->getRealPath(), null, null);
            }
        } catch (SuggestionException $e) {
            return response()->json(['success' => false, 'error' => $e->errorCode, 'message' => $e->getMessage(), 'errors' => $e->errors ?: null], $e->status);
        }

        return $this->ok(__('marketing.suggestions.purchase.photos_added', ['n' => count($r->file('photos'))]), route('marketer.suggestions.show', $s->id));
    }
}
