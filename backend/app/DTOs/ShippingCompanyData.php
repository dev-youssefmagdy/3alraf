<?php

namespace App\DTOs;

use App\Http\Requests\Admin\ShippingCompanyRequest;

final readonly class ShippingCompanyData
{
    /** @param array<int,array<string,mixed>> $rates */
    public function __construct(public array $name, public int $sortOrder, public bool $isActive, public ?string $absorbType, public ?string $absorbValue, public array $rates) {}

    public static function fromRequest(ShippingCompanyRequest $r): self
    {
        $n = fn ($x) => ($x === null || $x === '') ? null : $x;
        $rates = collect($r->input('rates', []))->map(fn ($x) => [
            // a city's id, or "state:<governorate>" for every city of it (ShippingCompanyService::syncRates expands it)
            'city_id' => str_starts_with((string) $x['city_id'], 'state:') ? (string) $x['city_id'] : (int) $x['city_id'],
            'price' => $n($x['price'] ?? null), 'cost' => $n($x['cost'] ?? null), 'absorb_type' => $n($x['absorb_type'] ?? null), 'absorb_value' => $n($x['absorb_value'] ?? null),
            'free_over' => $n($x['free_over'] ?? null), 'min_order' => $n($x['min_order'] ?? null),
            'eta_min_days' => $n($x['eta_min_days'] ?? null), 'eta_max_days' => $n($x['eta_max_days'] ?? null),
            'supports_cod' => filter_var($x['supports_cod'] ?? false, FILTER_VALIDATE_BOOL),
        ])->values()->all();

        return new self($r->cleanTranslations($r->input('name')), (int) $r->input('sort_order', 0), $r->boolean('is_active'), $n($r->input('absorb_type')), $n($r->input('absorb_value')), $rates);
    }

    public function toArray(): array
    {
        return ['name' => $this->name, 'sort_order' => $this->sortOrder, 'is_active' => $this->isActive, 'absorb_type' => $this->absorbType, 'absorb_value' => $this->absorbValue];
    }
}
