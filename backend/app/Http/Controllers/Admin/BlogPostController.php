<?php

namespace App\Http\Controllers\Admin;

use App\DataTables\BlogPostDataTable;
use App\DTOs\BlogPostData;
use App\Http\Requests\Admin\BlogPostRequest;
use App\Models\BlogPost;
use App\Services\BlogPostService;
use App\Services\Marketing\SeoMetaService;
use Illuminate\Database\Eloquent\Model;

class BlogPostController extends ResourceController
{
    protected static string $perm = 'blog_posts';

    protected static string $routeBase = 'admin.blog-posts';

    protected static string $view = 'admin.blog-posts';

    protected static string $titleKey = 'growth.blog_posts';

    protected static string $requestClass = BlogPostRequest::class;

    protected static string $dtoClass = BlogPostData::class;

    protected static string $tableClass = BlogPostDataTable::class;

    public function __construct(BlogPostService $service)
    {
        parent::__construct($service);
    }

    protected function blank(): Model
    {
        return new BlogPost(['is_active' => true]);
    }

    /** The meta title is kept in seo_metas (BlogPostService). */
    protected function formData(Model $model): array
    {
        return ['metaTitle' => $model->exists ? app(SeoMetaService::class)->values('blog_post', $model->id)['meta_title'] : []];
    }
}
