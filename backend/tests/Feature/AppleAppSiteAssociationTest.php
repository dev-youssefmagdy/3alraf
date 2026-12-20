<?php

it('serves the apple-app-site-association file as JSON for the app, keeping checkout and back office in the browser', function () {
    config(['services.apple.team_id' => null]);   // empty setting falls back to the team id
    $r = $this->get('/.well-known/apple-app-site-association')->assertOk()->assertHeader('Content-Type', 'application/json');
    $d = $r->json('applinks.details.0');
    expect($d['appIDs'])->toBe(['7858879WT7.com.alraf.shop']);
    $excluded = collect($d['components'])->where('exclude', true)->pluck('/')->all();
    expect($excluded)->toContain('/admin*', '/api/*', '/*/checkout*', '/*/payments/*', '/*/login*')
        ->and(end($d['components']))->toBe(['/' => '/*']);   // everything else opens the app; excludes must come first
});
