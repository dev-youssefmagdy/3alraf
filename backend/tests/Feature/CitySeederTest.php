<?php

use App\Models\City;
use App\Models\Country;
use Database\Seeders\CitySeeder;

it('seeds all countries and every city of the site country idempotently', function () {
    settings(['country' => 'EG']);
    $this->seed(CitySeeder::class);
    $this->seed(CitySeeder::class);

    expect(Country::count())->toBeGreaterThan(240)
        ->and(Country::where('code', 'EG')->first()->getTranslations('name')['ar'])->toBe('مصر');

    $cities = City::query()->get();
    expect($cities->count())->toBeGreaterThan(200)
        ->and($cities->pluck('state')->filter()->count())->toBe($cities->count() - 0 - $cities->whereNull('state')->count())
        ->and($cities->filter(fn ($c) => $c->getTranslations('name')['en'] === 'Cairo')->count())->toBe(1);
});

it('keeps same-named cities of different governorates apart, fills a missing governorate and does not bring back a deleted city', function () {
    settings(['country' => 'EG']);
    $this->seed(CitySeeder::class);
    $n = City::count();
    City::where('name->en', 'Faraskur')->firstOrFail()->delete();                 // an admin removes a city
    City::where('name->en', 'Tanta')->firstOrFail()->update(['state' => null]);   // a city saved before it had a governorate
    $this->seed(CitySeeder::class);

    expect(City::count())->toBe($n - 1)->and($n)->toBe(385)
        ->and(City::where('name->en', 'El Matareya')->count())->toBe(2)           // Cairo and Dakahlia
        ->and(City::where('name->en', 'Faraskur')->count())->toBe(0)
        ->and(City::where('name->en', 'Tanta')->first()->getTranslations('state')['en'])->toBe('Gharbia')
        ->and(City::get()->map(fn ($c) => $c->getTranslations('state')['en'] ?? '')->unique()->count())->toBe(27);
});
