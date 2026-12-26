<?php

// Admin CRUD of governorates: the name and the on/off switch reach their cities, and a governorate with cities cannot be deleted.

use App\Models\Admin;
use App\Models\City;
use App\Models\Governorate;
use Database\Seeders\CitySeeder;
use Database\Seeders\FoundationSeeder;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    $this->withoutVite();
    $this->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');
    $this->governorate = Governorate::create(['name' => ['ar' => 'دمياط', 'en' => 'Damietta'], 'is_active' => true]);
    $this->city = City::create(['name' => ['ar' => 'فارسكور', 'en' => 'Faraskur'], 'governorate_id' => $this->governorate->id, 'is_active' => true]);
});

it('creates and lists governorates, and refuses a name that is taken', function () {
    $this->postJson('/admin/governorates', ['name' => ['ar' => 'حلوان', 'en' => 'Helwan'], 'is_active' => 1])->assertOk();
    $this->postJson('/admin/governorates', ['name' => ['ar' => ' دمياط ', 'en' => 'Other']])->assertUnprocessable()->assertJsonValidationErrors('name.ar');

    $this->get('/admin/governorates')->assertOk();
    $this->get('/admin/governorates/create')->assertOk();
    $this->getJson('/admin/governorates/datatable?draw=1&start=0&length=50')->assertOk()->assertJsonFragment(['cities_count' => 1]);
    expect(Governorate::where('name->en', 'Helwan')->exists())->toBeTrue();
});

it('passes a new name and the on/off switch to its cities', function () {
    $url = "/admin/governorates/{$this->governorate->id}";
    $this->get("$url/edit")->assertOk()->assertSee('Damietta');

    $this->putJson($url, ['name' => ['ar' => 'دمياط الجديدة', 'en' => 'New Damietta'], 'is_active' => 1])->assertOk();
    expect($this->city->fresh()->getTranslations('state'))->toBe(['ar' => 'دمياط الجديدة', 'en' => 'New Damietta'])->and($this->city->fresh()->is_active)->toBeTrue();

    $this->city->update(['is_active' => false]);
    $this->putJson($url, ['name' => ['ar' => 'دمياط', 'en' => 'Damietta'], 'is_active' => 1])->assertOk();
    expect($this->city->fresh()->is_active)->toBeFalse(); // a rename alone leaves each city's own switch

    $this->putJson($url, ['name' => ['ar' => 'دمياط', 'en' => 'Damietta'], 'is_active' => 0])->assertOk();
    $this->putJson($url, ['name' => ['ar' => 'دمياط', 'en' => 'Damietta'], 'is_active' => 1])->assertOk();
    expect($this->city->fresh()->is_active)->toBeTrue();
});

it('deletes only a governorate without cities', function () {
    $url = "/admin/governorates/{$this->governorate->id}";
    $this->deleteJson($url)->assertUnprocessable();
    $this->city->delete();
    $this->deleteJson($url)->assertOk();
    expect(Governorate::count())->toBe(0);
});

it('puts a city in the governorate picked in its form', function () {
    $this->get("/admin/cities/{$this->city->id}/edit")->assertOk()->assertSee('name="governorate_id"', false);
    $other = Governorate::create(['name' => ['ar' => 'قنا', 'en' => 'Qena'], 'is_active' => true]);
    $form = ['name' => ['ar' => 'فارسكور', 'en' => 'Faraskur'], 'is_active' => 1];

    $this->putJson("/admin/cities/{$this->city->id}", $form + ['governorate_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('governorate_id');
    $this->putJson("/admin/cities/{$this->city->id}", $form + ['governorate_id' => $other->id])->assertOk();
    expect($this->city->fresh()->getTranslations('state'))->toBe(['ar' => 'قنا', 'en' => 'Qena']);
});

it('seeds each governorate once and links its cities', function () {
    $this->seed(CitySeeder::class);
    $this->seed(CitySeeder::class);

    expect(Governorate::count())->toBe(27)->and(City::whereNull('governorate_id')->count())->toBe(0)
        ->and($this->governorate->cities()->count())->toBe(11);
});
