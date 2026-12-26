<?php

namespace App\Services\Bosta;

use App\Exceptions\BostaException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Bosta API v2 (docs.bosta.co). Nothing here retries: creating a delivery twice means two paid deliveries. */
final class BostaClient
{
    private const BASE = 'https://app.bosta.co/api/v2';

    private const EGYPT = '60e4482c7cb7d4bc4849c4d5';

    /**
     * @param  array<string,mixed>  $body
     * @return array{bosta_id:string, tracking_number:string, state:?int}
     *
     * @throws BostaException
     */
    public function create(array $body): array
    {
        return $this->delivery($this->call('post', '/deliveries?apiVersion=1', $body)->json('data'))
            ?? throw new BostaException(__('bosta.errors.unclear'), refused: false);
    }

    /**
     * The delivery that carries our order number, null when Bosta has none.
     *
     * @return array{bosta_id:string, tracking_number:string, state:?int}|null
     *
     * @throws BostaException refused = this search cannot tell (not allowed for the key, or an answer we do not know)
     */
    public function findByReference(string $reference): ?array
    {
        $data = $this->call('post', '/deliveries/search', ['businessReference' => $reference], timeout: 10)->json('data');
        // Bosta's spec shows one delivery here, other integrations report a list under `deliveries`
        $rows = $data['deliveries'] ?? (isset($data['_id']) ? [$data] : $data);
        if ($rows === []) {
            return null;
        }

        return $this->delivery(collect(is_array($rows) ? $rows : [])->first(fn ($d) => data_get($d, 'businessReference') === $reference))
            ?? throw new BostaException(__('bosta.errors.unclear'), refused: true);
    }

    /**
     * The airway bill to print and stick on the parcel, as PDF bytes.
     *
     * @throws BostaException
     */
    public function airwayBill(string $trackingNumber): string
    {
        $r = $this->call('post', '/deliveries/mass-awb', ['trackingNumbers' => $trackingNumber, 'requestedAwbType' => 'A4', 'lang' => 'ar']);
        $base64 = $r->json('data') ?? $r->json() ?? $r->body();   // the docs promise base64 but do not say if it is wrapped in JSON
        $pdf = is_string($base64) ? (string) base64_decode($base64, true) : '';

        return str_starts_with($pdf, '%PDF') ? $pdf : throw new BostaException(__('bosta.errors.unclear'), refused: false);
    }

    /**
     * Every Bosta city with its districts: a public list, so it is read without the key.
     *
     * @return non-empty-list<array<string,mixed>>
     *
     * @throws BostaException
     */
    public function districts(): array
    {
        $rows = $this->call('get', '/cities/getAllDistricts', ['countryId' => self::EGYPT], timeout: 10, signed: false)->json('data');

        return is_array($rows) && $rows !== [] ? $rows : throw new BostaException(__('bosta.errors.unclear'), refused: false);
    }

    /** @throws BostaException */
    private function call(string $method, string $path, array $data, int $timeout = 20, bool $signed = true): Response
    {
        try {
            $r = Http::baseUrl(self::BASE)->withHeaders($signed ? ['Authorization' => BostaSettings::get('api_key')] : [])
                ->acceptJson()->connectTimeout(5)->timeout($timeout)->{$method}($path, $data);
        } catch (ConnectionException) {
            throw new BostaException(__('bosta.errors.no_answer'), refused: false);
        }
        if ($r->successful() && $r->json('success') !== false) {
            return $r;
        }
        $message = $r->json('message');
        $message = is_string($message) && $message !== '' ? $message : __('bosta.errors.http', ['status' => $r->status()]);
        if ($signed && in_array($r->status(), [401, 403], true)) {
            $message = __('bosta.errors.key').' '.$message;   // Bosta's own words may not even name the key
        }

        throw new BostaException(Str::limit($message, 400), refused: $r->successful() || ($r->clientError() && $r->status() !== 408));
    }

    /** @return array{bosta_id:string, tracking_number:string, state:?int}|null null = this is not a delivery */
    private function delivery(mixed $d): ?array
    {
        $id = data_get($d, '_id');
        $tracking = data_get($d, 'trackingNumber');
        if (! is_scalar($id) || ! is_scalar($tracking) || $id === '' || $tracking === '') {
            return null;
        }
        $state = data_get($d, 'state.code') ?? data_get($d, 'state');

        return ['bosta_id' => (string) $id, 'tracking_number' => (string) $tracking, 'state' => is_numeric($state) ? (int) $state : null];
    }
}
