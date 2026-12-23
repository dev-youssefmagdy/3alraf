<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** POST admin/products/{product}/image-discovery/{candidate}/apply (products.edit). */
class ImageDiscoveryApplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['rights_confirmed' => ['nullable', 'boolean']];
    }
}
