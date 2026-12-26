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

    /** Our cities that Bosta files under another of its cities than their governorate: governorate => [city => Bosta city], as key() writes them. */
    private const MOVED = [
        'الجيزه' => ['المهندسين' => 'القاهره', 'العجوزه' => 'القاهره'], 'القليوبيه' => ['العبور' => 'القاهره'], 'القاهره' => ['عزبهالنخل' => 'القليوبيه'], 'الاقصر' => ['اسنا' => 'قنا'],
        'مطروح' => ['مارينا' => self::NORTH_COAST, self::NORTH_COAST => self::NORTH_COAST], 'الاسكندريه' => ['سيديكرير' => self::NORTH_COAST],
    ];

    private const NORTH_COAST = 'الساحلالشمالي';

    /** Our cities whose district Bosta spells in its own way: our name => Bosta's, as key() writes them. */
    private const SPELLED = [
        'ملوي' => 'مالاوي', 'سمالوط' => 'سملوط', 'ههيا' => 'هيهيا', 'ايتايالبارود' => 'اتايالبارود', 'ابوتشت' => 'ابوطشت', 'الزينيه' => 'الزينيا', 'بورفواد' => 'بورفءاد',
        'حدايقالقبه' => 'حداءقالقبه', 'فلمنج' => 'فليمينج', 'امبروزو' => 'امبروز', 'البصيليه' => 'البصليه', 'الرديسيه' => 'الراديسه',
    ];

    private ?array $areas = null;

    public function __construct(private BostaClient $client) {}

    /** @return array<string, array{name:string, ar:string, districts:array<string, array{name:string, zone:string, en:string}>, closed:list<string>}> by key() of the Arabic name; [] = Bosta's list cannot be read now */
    public function all(): array
    {
        return $this->areas ??= Cache::get('bosta.areas') ?? $this->load();
    }

    /** @return array{name:string, ar:string, districts:array<string, array{name:string, zone:string, en:string}>, closed:list<string>}|null the Bosta city our city belongs to */
    public function forCity(City $city): ?array
    {
        [$state, $name] = self::keys($city);

        return $this->all()[self::MOVED[$state][$name] ?? self::OTHER_NAMES[$state] ?? $state] ?? null;
    }

    /**
     * The district of an address. Certain only when exactly one district carries our city's name; anything else is a suggestion a person has to check.
     *
     * @param  array{districts:array<string, array{name:string, zone:string, en:string}>, closed:list<string>}  $area
     * @return array{id:?string, certain:bool, closed:bool} closed = Bosta knows our city but does not deliver there now
     */
    public function district(array $area, City $city, string $address): array
    {
        [$state, $name] = self::keys($city);
        $name = self::SPELLED[$name] ?? $name;
        $all = collect($area['districts'])->map(fn (array $d) => ['name' => self::key($d['name']), 'zone' => self::key($d['zone'])]);
        $same = $all->where('name', $name);
        if ($same->count() === 1) {
            // on the North Coast this is one general district beside 155 resorts
            return ['id' => (string) $same->keys()->first(), 'certain' => $name !== self::NORTH_COAST, 'closed' => false];
        }
        // the longest district name written in the address, inside the zone named like our city (مدينة نصر is a zone of 30 districts);
        // Bosta adds the zone in brackets, "الحي السابع (مدينه نصر)", which no customer writes
        $zone = $all->where('zone', $name);
        if ($zone->isEmpty() && $name === $state) {
            $zone = $all;   // "الجيزة / الجيزة" says no more than the governorate. For a town this would be wrong: its streets are often named after other towns
        }
        $address = self::key($address);
        $written = $zone->map(fn (array $d, string $id) => self::key((string) preg_replace('/\(.*?\)/u', '', $area['districts'][$id]['name'])))
            ->filter(fn (string $d) => mb_strlen($d) > 3 && str_contains($address, $d))
            ->sortByDesc(fn (string $d) => mb_strlen($d));

        return ['id' => $written->isEmpty() ? null : (string) $written->keys()->first(), 'certain' => false, 'closed' => $same->isEmpty() && $zone->isEmpty() && in_array($name, $area['closed'], true)];
    }

    /** `districts` = only what Bosta delivers to, so a closed city keeps an empty list. `closed` = the names of the rest, as key() writes them. */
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
                ->mapWithKeys(fn (array $d) => [$d['districtId'] => ['name' => $d['districtOtherName'] ?? '', 'zone' => $d['zoneOtherName'] ?? '', 'en' => ($d['zoneName'] ?? '').' - '.($d['districtName'] ?? '')]])
                ->sortBy([['zone', 'asc'], ['name', 'asc']])->all(),
            'closed' => collect($c['districts'] ?? [])->where('dropOffAvailability', '!=', true)->map(fn (array $d) => self::key($d['districtOtherName'] ?? ''))->values()->all(),
        ]])->all();
        // a failed download is remembered for a minute too, so the order page does not wait for Bosta on every view
        Cache::put('bosta.areas', $areas, $areas === [] ? now()->addMinute() : now()->addDay());

        return $areas;
    }

    /** @return array{string, string} our governorate and city, as key() writes them */
    private static function keys(City $city): array
    {
        $name = $city->getTranslation('name', 'ar') ?? '';

        return [self::key($city->getTranslation('state', 'ar') ?? $name), self::key($name)];
    }

    /** Arabic names compared without spaces, vowel marks and the letters people mix: أ إ آ / ا, ة / ه, ى / ي, ؤ / و, ئ / ي. */
    private static function key(string $name): string
    {
        $name = strtr(mb_strtolower(Phone::ascii($name)), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي', 'ـ' => '']);

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $name);
    }
}
