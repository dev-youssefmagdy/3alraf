<?php

namespace App\Http\Requests\Admin;

use App\Services\Bosta\BostaSettings;
use Illuminate\Validation\Rule;

class BostaShipmentRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'district_id' => ['required', 'string', 'max:64'],   // checked against Bosta's own list in BostaShipments::send
            'size' => ['required', Rule::in(BostaSettings::SIZES)],
            'courier_note' => ['nullable', 'string', 'max:255'],
            'checked' => ['nullable', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return (array) trans('bosta.fields') + parent::attributes();
    }
}
