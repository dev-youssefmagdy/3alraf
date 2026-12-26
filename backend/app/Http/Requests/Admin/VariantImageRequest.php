<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** A variant's picture on the product edit page: a new upload, or the id of a picture already uploaded for the same product. */
class VariantImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'image' => ['required_without:image_id', 'image', 'max:15360'],
            'image_id' => ['required_without:image', 'integer', 'min:1'],
        ];
    }
}
