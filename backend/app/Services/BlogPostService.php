<?php

namespace App\Services;

use App\Repositories\Contracts\BlogPostRepositoryInterface;
use App\Services\Marketing\SeoMetaService;
use Illuminate\Database\Eloquent\Model;

/**
 * Blog posts. Besides the columns of the DTO: the cover image (media disk, `blog` upload directory) and the meta title, which lives in
 * seo_metas where SEO suggestions write it too. A DTO built without them (suggestions, publish) leaves both as they are.
 */
class BlogPostService extends CrudService
{
    public function __construct(BlogPostRepositoryInterface $repo, private ImageUploadService $images, private SeoMetaService $metas)
    {
        parent::__construct($repo);
    }

    public function create(object $dto): Model
    {
        return $this->saveMetaTitle(parent::create($dto), $dto);
    }

    public function update(Model $model, object $dto): Model
    {
        return $this->saveMetaTitle(parent::update($model, $dto), $dto);
    }

    protected function payload(object $dto, ?Model $model = null): array
    {
        $data = $dto->toArray();
        if ($dto->cover) {
            $data['cover_image'] = $this->images->storeSingle($dto->cover, 'blog', $model?->cover_image);
        } elseif ($dto->removeCover && $model?->cover_image) {
            $this->images->deletePath($model->cover_image);
            $data['cover_image'] = null;
        }

        return $data;
    }

    /** A deleted post does not keep its cover file. */
    protected function guardDelete(Model $model): void
    {
        $this->images->deletePath($model->cover_image);
    }

    private function saveMetaTitle(Model $post, object $dto): Model
    {
        $stored = $this->metas->values('blog_post', $post->id);
        if ($dto->metaTitle !== null && $dto->metaTitle != $stored['meta_title']) {
            $this->metas->put('blog_post', $post->id, $dto->metaTitle, $stored['meta_description']);
        }

        return $post;
    }
}
