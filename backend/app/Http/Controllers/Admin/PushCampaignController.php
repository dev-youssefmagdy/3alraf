<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Language;
use App\Models\PushCampaign;
use App\Services\Push\PushCampaignService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/** Admin → Push notifications: write and send a notification to every device, switch the automatic ones, see what was sent. */
class PushCampaignController extends Controller implements HasMiddleware
{
    public function __construct(private PushCampaignService $push) {}

    public static function middleware(): array
    {
        return [new Middleware('can:settings.view', only: ['index']), new Middleware('can:settings.edit', only: ['store', 'auto'])];
    }

    public function index()
    {
        return view('admin.push.index', [
            'languages' => Language::activeList(),
            'campaigns' => PushCampaign::latest('id')->limit(30)->get(),
            'devices' => Device::query()->selectRaw('platform, count(*) as n')->groupBy('platform')->pluck('n', 'platform'),
            'flags' => $this->push->autoFlags(),
            'live' => config('mobile.push.driver') === 'fcm',
        ]);
    }

    public function store(Request $r): JsonResponse
    {
        $main = config('app.locale');
        $d = $r->validate([
            'title' => ['required', 'array'], "title.{$main}" => ['required', 'string', 'max:80'], 'title.*' => ['nullable', 'string', 'max:80'],
            'body' => ['required', 'array'], "body.{$main}" => ['required', 'string', 'max:240'], 'body.*' => ['nullable', 'string', 'max:240'],
            'url' => ['nullable', 'url:https', 'max:500'],
        ]);
        $codes = Language::activeList()->pluck('code')->all();
        $this->push->broadcast(array_filter(array_intersect_key($d['title'], array_flip($codes))), array_filter(array_intersect_key($d['body'], array_flip($codes))), $d['url'] ?? null);

        return $this->ok(__('push.queued'), route('admin.push.index'));
    }

    public function auto(Request $r): JsonResponse
    {
        $this->push->saveAutoFlags($r->only(PushCampaignService::AUTO));

        return $this->ok(__('admin.saved'), route('admin.push.index'));
    }
}
