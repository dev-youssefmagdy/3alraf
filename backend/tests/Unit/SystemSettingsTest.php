<?php

use App\Models\Setting;
use App\Services\SystemSettingsService;
use App\Support\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

it('applies stored values over config and keeps secrets when left blank', function () {
    Setting::put('sys_media_signed_ttl', 123, true);
    Setting::put('sys_reverb_app_secret', 'tok', true);
    Setting::flush();
    SystemSettings::apply();
    expect(config('media.signed_ttl_minutes'))->toBe(123)->and(config('broadcasting.connections.reverb.secret'))->toBe('tok');

    app(SystemSettingsService::class)->update(['reverb_app_secret' => '', 'reverb_host' => 'ws.example.test'], null);
    SystemSettings::apply();
    expect(config('broadcasting.connections.reverb.secret'))->toBe('tok')->and(config('broadcasting.connections.reverb.options.host'))->toBe('ws.example.test');
})->uses(TestCase::class, RefreshDatabase::class);
