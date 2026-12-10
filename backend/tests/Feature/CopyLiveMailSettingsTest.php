<?php

use App\Models\Setting;
use Illuminate\Support\Facades\DB;

it('refuses to copy the current database onto itself', function () {
    $this->artisan('settings:copy-live-mail', ['--from' => DB::connection()->getDatabaseName()])
        ->expectsOutputToContain('onto itself')
        ->assertFailed();
});

it('leaves the mail settings untouched when the live database cannot be read', function () {
    Setting::putMany(['sys_mail_host' => 'smtp.dev.test']);

    $this->artisan('settings:copy-live-mail', ['--from' => 'no_such_live_db_'.uniqid()])
        ->expectsOutputToContain('Live mail settings not copied')
        ->assertFailed();

    expect(Setting::get('sys_mail_host'))->toBe('smtp.dev.test');
});
