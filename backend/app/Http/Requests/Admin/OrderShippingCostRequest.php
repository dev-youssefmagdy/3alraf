<?php

namespace App\Http\Requests\Admin;

class OrderShippingCostRequest extends BaseRequest
{
    public function rules(): array
    {
        return ['shipping_cost' => ['required', 'numeric', 'min:0', 'max:999999999999']];
    }
}
