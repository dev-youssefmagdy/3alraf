{{-- Address location: the governorate first, then its cities (markaz / district). Only city_id is sent; lib/storefront.js narrows the
     city list ([data-city-picker]) and without JS the full list stays usable. Cities with no governorate sit under "other". --}}
@props(['cities', 'value' => null])
@php
    $picked = (string) old('city_id', $value);
    $states = $cities->map(fn ($c) => (string) $c->state)->unique()->values();   // in the cities' own order: the capital first
    $current = $cities->first(fn ($c) => (string) $c->id === $picked);
@endphp
<div class="contents" data-city-picker>
    <x-ui.field name="state" :label="__('store.governorate')" required>
        <select id="f-state" class="form-control" data-state-select autocomplete="address-level1">
            <option value="">{{ __('store.select_governorate') }}</option>
            @foreach ($states as $s)<option value="{{ $s !== '' ? $s : '-' }}" @selected($current && (string) $current->state === $s)>{{ $s !== '' ? $s : __('store.other_cities') }}</option>@endforeach
        </select>
    </x-ui.field>
    <x-ui.field name="city_id" :label="__('store.city')" required>
        <select id="f-city_id" name="city_id" class="form-control" required autocomplete="address-level2">
            <option value="">{{ __('store.select_city') }}</option>
            @foreach ($cities as $c)<option value="{{ $c->id }}" data-state="{{ (string) $c->state !== '' ? $c->state : '-' }}" @selected((string) $c->id === $picked)>{{ $c->name }}</option>@endforeach
        </select>
    </x-ui.field>
</div>
