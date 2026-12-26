<?php

namespace App\Services\Bosta;

use App\Exceptions\BostaException;
use App\Models\City;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;

/** Bosta accepts only its own cities and districts: this is its public list (kept one day) and how our governorates and cities map to it. */
final class BostaAreas
{
    /** Governorates Bosta calls by another name, both sides as key() writes them. The other 26 are the same once spelling is evened out. */
    private const OTHER_NAMES = ['مطروح' => 'مرسيمطروح'];

    private ?array $areas = null;

    public function __construct(private BostaClient $client) {}

    /** @return array<string, array{name:string, ar:string, districts:array<string, array{name:string, zone:string}>}> by key() of the Arabic name; [] = Bosta's list cannot be read now */
    public function all(): array
    {
        return $this->areas ??= Cache::get('bosta.areas') ?? $this->load();
    }

    /** @return array{name:string, ar:string, districts:array<string, array{name:string, zone:string}>}|null the Bosta city of our city's governorate */
    public function forCity(City $city): ?array
    {
        $key = self::key($city->getTranslation('state', 'ar') ?? $city->getTranslation('name', 'ar') ?? '');

        return $this->all()[self::OTHER_NAMES[$key] ?? $key] ?? null;
    }

    /**
     * The district of an address. Certain only when exactly one district carries our city's name; anything else is a suggestion a person has to check.
     *
     * @param  array{districts:array<string, array{name:string, zone:string}>}  $area
     * @return array{id:?string, certain:bool}
     */
    public function district(array $area, City $city, string $address): array
    {
        $name = self::key($city->getTranslation('name', 'ar') ?? '');
        $all = collect($area['districts'])->map(fn (array $d) => ['name' => self::key($d['name']), 'zone' => self::key($d['zone'])]);
        $same = $all->where('name', $name);
        if ($same->count() === 1) {
            return ['id' => (string) $same->keys()->first(), 'certain' => true];
        }
        // the longest district name written in the address, inside the zone named like our city when there is one (مدينة نصر is a zone of 30 districts);
        // Bosta adds the zone in brackets, "الحي السابع (مدينه نصر)", which no customer writes
        $address = self::key($address);
        $written = $all->where('zone', $name)->whenEmpty(fn () => $all)
            ->map(fn (array $d, string $id) => self::key((string) preg_replace('/\(.*?\)/u', '', $area['districts'][$id]['name'])))
            ->filter(fn (string $d) => mb_strlen($d) > 3 && str_contains($address, $d))
            ->sortByDesc(fn (string $d) => mb_strlen($d));

        return ['id' => $written->isEmpty() ? null : (string) $written->keys()->first(), 'certain' => false];
    }

    /** Only what Bosta delivers to: a closed city keeps an empty list. */
    private function load(): array
    {
        try {
            $cities = $this->client->districts();
        } catch (BostaException) {
            $cities = [];
        }
        $areas = collect($cities)->whereNotNull('cityName')->whereNotNull('cityOtherName')->mapWithKeys(fn (array $c) => [self::key($c['cityOtherName']) => [
            'name' => $c['cityName'], 'ar' => $c['cityOtherName'],
            'districts' => collect(($c['dropOffAvailability'] ?? false) ? $c['districts'] ?? [] : [])->where('dropOffAvailability', true)->whereNotNull('districtId')
                ->mapWithKeys(fn (array $d) => [$d['districtId'] => ['name' => $d['districtOtherName'] ?? '', 'zone' => $d['zoneOtherName'] ?? '']])
                ->sortBy([['zone', 'asc'], ['name', 'asc']])->all(),
        ]])->all();
        // a failed download is remembered for a minute too, so the order page does not wait for Bosta on every view
        Cache::put('bosta.areas', $areas, $areas === [] ? now()->addMinute() : now()->addDay());

        return $areas;
    }

    /** Arabic names compared without spaces, vowel marks and the letters people mix: أ إ آ / ا, ة / ه, ى / ي, ؤ / و, ئ / ي. */
    private static function key(string $name): string
    {
        $name = strtr(mb_strtolower(Phone::ascii($name)), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي', 'ـ' => '']);

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $name);
    }
}
