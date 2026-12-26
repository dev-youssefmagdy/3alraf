<?php

namespace App\Http\Requests\Admin;

class CityRequest extends BaseRequest
{
    public function rules(): array
    {
        return $this->translatable('name') + ['governorate_id' => ['nullable', $this->existsRule('governorates', true)], 'sort_order' => ['nullable', 'integer', 'min:0'], 'is_active' => ['nullable', 'boolean']];
    }
}
