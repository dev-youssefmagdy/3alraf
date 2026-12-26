<?php

namespace App\DTOs;

use App\Http\Requests\Admin\CityRequest;

final readonly class CityData
{
    public function __construct(public array $name, public ?int $governorateId, public int $sortOrder, public bool $isActive) {}

    public static function fromRequest(CityRequest $r): self
    {
        return new self($r->cleanTranslations($r->input('name')), $r->filled('governorate_id') ? $r->integer('governorate_id') : null, (int) $r->input('sort_order', 0), $r->boolean('is_active'));
    }

    public function toArray(): array
    {
        return ['name' => $this->name, 'governorate_id' => $this->governorateId, 'sort_order' => $this->sortOrder, 'is_active' => $this->isActive];
    }
}
