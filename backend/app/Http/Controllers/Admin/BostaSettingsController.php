<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BostaSettingsRequest;
use App\Models\ShippingCompany;
use App\Services\Bosta\BostaSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Arr;

/** Page "ربط بوسطة": the key, the automatic switch and which shipping company is Bosta. The key goes in and is never shown again. */
class BostaSettingsController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:general_settings.view', only: ['edit']), new Middleware('can:general_settings.edit', only: ['update'])];
    }

    public function edit()
    {
        $settings = BostaSettings::all();

        return view('admin.settings.bosta', ['hasKey' => $settings['api_key'] !== '', 'settings' => Arr::except($settings, ['api_key', 'webhook_secret']),
            'companies' => ShippingCompany::query()->orderBy('sort_order')->get()->mapWithKeys(fn (ShippingCompany $c) => [$c->id => $c->name])->all()]);
    }

    public function update(BostaSettingsRequest $request): JsonResponse
    {
        BostaSettings::save($request->settings());

        return $this->ok(__('admin.saved'), route('admin.bosta.edit'));
    }
}
