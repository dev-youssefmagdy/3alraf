<?php

namespace App\Http\Requests\Admin;

class CityRequest extends BaseRequest
{
    public function rules(): array
    {
        return $this->translatable('name') + $this->translatable('state', false) + ['sort_order' => ['nullable', 'integer', 'min:0'], 'is_active' => ['nullable', 'boolean']];
    }
}
