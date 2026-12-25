<?php

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Rule;

class BlogPostRequest extends BaseRequest
{
    public function rules(): array
    {
        return $this->translatable('title') + $this->translatable('excerpt', false, 500) + $this->translatable('content', false, 100000) + $this->translatable('meta_description', false, 200)
            + $this->translatable('meta_title', false, 120) + [
                'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('blog_posts', 'slug')->ignore($this->id())],
                'is_active' => ['nullable', 'boolean'],
                'published_at' => ['nullable', 'date'],
                'cover' => ['nullable', 'image', 'max:15360'],
                'remove_cover' => ['nullable', 'boolean'],
            ];
    }

    public function attributes(): array
    {
        return parent::attributes() + trans('growth.fields');
    }
}
