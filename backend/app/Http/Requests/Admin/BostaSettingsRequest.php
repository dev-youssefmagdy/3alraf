<?php

namespace App\Http\Requests\Admin;

use App\Services\Bosta\BostaSettings;
use Illuminate\Validation\Rule;

class BostaSettingsRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'api_key' => ['nullable', 'string', 'max:500', 'regex:/^[\x21-\x7E]+$/'],   // goes into a header: one word of plain characters
            'auto' => ['required', 'boolean'],
            'shipping_company_id' => ['nullable', 'integer', $this->existsRule('shipping_companies', true)],
            'size' => ['required', Rule::in(BostaSettings::SIZES)],
            'location_id' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function attributes(): array
    {
        return (array) trans('bosta.fields') + parent::attributes();
    }

    /** An empty key field keeps the saved key. @return array<string,mixed> */
    public function settings(): array
    {
        return ['auto' => $this->boolean('auto'), 'shipping_company_id' => (int) $this->validated('shipping_company_id'), 'size' => $this->validated('size'),
            'location_id' => (string) $this->validated('location_id')] + ($this->filled('api_key') ? ['api_key' => $this->validated('api_key')] : []);
    }
}
