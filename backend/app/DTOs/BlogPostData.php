<?php

namespace App\DTOs;

use App\Http\Requests\Admin\BlogPostRequest;
use Illuminate\Http\UploadedFile;

final readonly class BlogPostData
{
    /**
     * @param  array<string,string>|null  $metaTitle  per locale, kept in seo_metas; null = this save does not carry one (suggestions, publish)
     * @param  UploadedFile|null  $cover  new cover image; null = keep the current one unless $removeCover
     */
    public function __construct(public string $slug, public array $title, public array $excerpt, public array $content, public array $metaDescription, public bool $isActive, public ?string $publishedAt,
        public ?array $metaTitle = null, public ?UploadedFile $cover = null, public bool $removeCover = false) {}

    public static function fromRequest(BlogPostRequest $r): self
    {
        return new self(strtolower(trim($r->input('slug'))), $r->cleanTranslations($r->input('title')), $r->cleanTranslations($r->input('excerpt')), $r->cleanTranslations($r->input('content')),
            $r->cleanTranslations($r->input('meta_description')), $r->boolean('is_active'), $r->filled('published_at') ? $r->input('published_at') : null,
            $r->cleanTranslations($r->input('meta_title')), $r->file('cover'), $r->boolean('remove_cover'));
    }

    /** Columns of blog_posts. The cover and the meta title are written by BlogPostService. */
    public function toArray(): array
    {
        return ['slug' => $this->slug, 'title' => $this->title, 'excerpt' => $this->excerpt, 'content' => $this->content, 'meta_description' => $this->metaDescription,
            'is_active' => $this->isActive, 'published_at' => $this->publishedAt ?? ($this->isActive ? now() : null)];
    }
}
