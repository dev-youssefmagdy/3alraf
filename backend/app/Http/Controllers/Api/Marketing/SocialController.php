<?php

namespace App\Http\Controllers\Api\Marketing;

use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use App\Support\Marketing\MarketingResponse;
use Illuminate\Http\JsonResponse;

/** GET social/accounts (marketing:read): which platforms are connected, so Claude drafts only for those. No ids or tokens are returned. */
class SocialController extends Controller
{
    public function accounts(): JsonResponse
    {
        return MarketingResponse::ok(collect(config('social.platforms'))->map(function ($p) {
            $a = SocialAccount::for($p);

            return ['platform' => $p, 'connected' => $a->isConnected(), 'name' => $a->isConnected() ? $a->account_name : null,
                'formats' => ['instagram' => ['post', 'carousel', 'reel', 'story'], 'facebook' => ['post', 'video'], 'tiktok' => ['video', 'post']][$p],
                'needs_media' => $p !== 'facebook'];
        })->values()->all());
    }
}
