<?php

use App\Models\Customer;
use Database\Seeders\FoundationSeeder;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    $this->seed(FoundationSeeder::class);
    $rsa = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($rsa, $this->pem);
    $d = openssl_pkey_get_details($rsa)['rsa'];
    $b64 = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    $ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($ec, $ecPem);
    $file = tempnam(sys_get_temp_dir(), 'ak');
    file_put_contents($file, $ecPem);
    config(['services.apple' => ['client_ids' => ['com.alraf.shop'], 'team_id' => 'TEAM', 'key_id' => 'KEY', 'private_key' => $file]]);
    Http::fake([
        'appleid.apple.com/auth/keys' => Http::response(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($d['n']), 'e' => $b64($d['e'])]]]),
        'appleid.apple.com/auth/token' => Http::response(['refresh_token' => 'r-123']),
        'appleid.apple.com/auth/revoke' => Http::response([]),
    ]);
    $this->token = fn (array $claims) => JWT::encode($claims + ['iss' => 'https://appleid.apple.com', 'aud' => 'com.alraf.shop', 'exp' => time() + 600, 'iat' => time()], $this->pem, 'RS256', 'k1');
});

it('signs in with Apple, links by verified e-mail, keeps the refresh token and revokes it on account deletion', function () {
    $r = $this->postJson('/api/v1/auth/apple', ['id_token' => ($this->token)(['sub' => 'apple-1', 'email' => 'new@privaterelay.appleid.com', 'email_verified' => 'true']), 'authorization_code' => 'c1', 'name' => 'Sara'])
        ->assertOk()->assertJsonPath('success', true);
    $c = Customer::where('apple_id', 'apple-1')->sole();
    expect($c->name)->toBe('Sara')->and($c->apple_refresh_token)->toBe('r-123')->and($c->password)->toBeNull();
    Http::assertSent(fn ($req) => str_ends_with($req->url(), '/auth/token') && $req['client_id'] === 'com.alraf.shop' && $req['code'] === 'c1');

    // existing e-mail account is linked, not duplicated
    $this->postJson('/api/v1/auth/apple', ['id_token' => ($this->token)(['sub' => 'apple-2', 'email' => 'customer@egy.test', 'email_verified' => true])])->assertOk();
    expect(Customer::where('email', 'customer@egy.test')->value('apple_id'))->toBe('apple-2');

    // bad audience / unverified e-mail are refused
    $this->postJson('/api/v1/auth/apple', ['id_token' => ($this->token)(['sub' => 'x', 'aud' => 'com.other.app'])])->assertStatus(422);
    $this->postJson('/api/v1/auth/apple', ['id_token' => ($this->token)(['sub' => 'apple-3', 'email' => 'z@z.test'])])->assertStatus(422);

    $bearer = $r->json('data.token') ?? $r->json('data.access_token');
    $this->deleteJson('/api/v1/auth/me', ['confirm' => true], ['Authorization' => 'Bearer '.$bearer])->assertOk();
    Http::assertSent(fn ($req) => str_ends_with($req->url(), '/auth/revoke') && $req['token'] === 'r-123');
    expect(Customer::withTrashed()->find($c->id)->apple_id)->toBeNull();
});
