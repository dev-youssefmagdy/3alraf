<?php

namespace Database\Seeders;

use App\Models\City;
use App\Models\Country;
use App\Models\Governorate;
use Illuminate\Database\Seeder;

/**
 * Seeds the cities of the site country (setting `country`) from database/data/cities/{COUNTRY_CODE}.json (state => cities).
 * Idempotent and additive: a city is matched by governorate + English name (several governorates share a city name), a city that has
 * no governorate yet (e.g. the OperationsSeeder demo ones) by its English name alone. Nothing is deleted or renamed, and a city an admin
 * deleted is not brought back.
 */
class CitySeeder extends Seeder
{
    public function run(): void
    {
        $this->call(CountrySeeder::class);

        $code = strtoupper((string) setting('country'));
        $file = database_path("data/cities/{$code}.json");
        $country = Country::where('code', $code)->first();
        if (! $country || ! is_file($file)) {
            return;
        }

        $all = City::withTrashed()->get();
        $placed = $all->filter(fn ($c) => $c->getTranslations('state'))->keyBy(fn ($c) => ($c->getTranslations('state')['en'] ?? '').'|'.($c->getTranslations('name')['en'] ?? ''));
        $loose = $all->reject(fn ($c) => $c->getTranslations('state'))->keyBy(fn ($c) => $c->getTranslations('name')['en'] ?? '');
        $governorates = Governorate::all()->keyBy(fn ($g) => $g->getTranslations('name')['en'] ?? '');
        $order = (int) City::query()->max('sort_order') + 1;

        foreach (json_decode(file_get_contents($file), true) as $state) {
            $governorate = $governorates[$state['state']['en']] ??= Governorate::create(['name' => $state['state'], 'is_active' => true]);
            foreach ($state['cities'] as $c) {
                $key = $state['state']['en'].'|'.$c['en'];
                if ($row = $placed->get($key) ?? $loose->pull($c['en'])) {
                    if (! $row->trashed()) {
                        $row->update(['country_id' => $country->id, 'governorate_id' => $row->governorate_id ?? $governorate->id]);
                    }
                    $placed[$key] = $row;

                    continue;
                }
                $placed[$key] = City::query()->create([
                    'country_id' => $country->id, 'name' => $c, 'governorate_id' => $governorate->id, 'sort_order' => $order++, 'is_active' => true,
                ]);
            }
        }
    }
}
