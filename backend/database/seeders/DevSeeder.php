<?php

namespace Database\Seeders;

/** Dev / review seed (`php artisan seed:dev`): DatabaseSeeder's demo accounts, operations, orders and marketing rows plus the gift catalog WITH its planned opening stock (GiftCatalogSeeder), so every product can be bought. */
class DevSeeder extends FoundationSeeder
{
    protected function demo(): void
    {
        $this->call([CountrySeeder::class, CitySeeder::class, GiftCatalogSeeder::class]);
    }
}
