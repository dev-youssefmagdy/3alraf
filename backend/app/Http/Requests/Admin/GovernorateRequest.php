<?php

namespace App\Http\Requests\Admin;

use App\Models\Governorate;
use Illuminate\Validation\Validator;

class GovernorateRequest extends BaseRequest
{
    public function rules(): array
    {
        return $this->translatable('name') + ['is_active' => ['nullable', 'boolean']];
    }

    /** Checkout and the shipping prices group cities by the governorate's name: two of one name would become one. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            $others = Governorate::query()->when($this->id(), fn ($q, $id) => $q->whereKeyNot($id))->get();
            foreach ((array) $this->input('name') as $lang => $name) {
                $name = is_string($name) ? mb_strtolower(trim($name)) : '';
                if ($name !== '' && $others->contains(fn (Governorate $g) => mb_strtolower($g->getTranslations('name')[$lang] ?? '') === $name)) {
                    $v->errors()->add("name.$lang", __('ops.governorate_exists'));
                }
            }
        });
    }
}
