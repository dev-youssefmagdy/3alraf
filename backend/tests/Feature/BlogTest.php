<?php

use App\Models\Admin;
use App\Models\BlogPost;
use App\Services\BlogPostService;
use App\Services\ImageUploadService;
use App\Services\Marketing\SeoMetaService;
use App\Services\Marketing\Suggestions\EntityDtos;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
});

it('storefront shows only active, published posts and sanitises content', function () {
    BlogPost::create(['slug' => 'live', 'title' => ['en' => 'Live post'], 'content' => ['en' => '<p>Hello</p><script>bad()</script>'], 'is_active' => true, 'published_at' => now()->subDay()]);
    BlogPost::create(['slug' => 'draft', 'title' => ['en' => 'Draft post'], 'is_active' => false]);
    BlogPost::create(['slug' => 'future', 'title' => ['en' => 'Future post'], 'is_active' => true, 'published_at' => now()->addDay()]);
    $this->get('/en/blog')->assertOk()->assertSee('Live post')->assertDontSee('Draft post')->assertDontSee('Future post');
    $this->get('/en/blog/live?lang=en')->assertOk()->assertSee('<p>Hello</p>', false)->assertDontSee('bad()');
    $this->get('/en/blog/draft')->assertNotFound();
});

it('admin can open the blog list and create form', function () {
    $this->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');
    $this->get('/admin/blog-posts')->assertOk();
    $this->get('/admin/blog-posts/create')->assertOk();
    $this->postJson('/admin/blog-posts', ['slug' => 'hello', 'title' => ['ar' => 'مرحبا', 'en' => 'Hello'], 'content' => ['ar' => 'x'], 'is_active' => 1])->assertSuccessful();
    expect(BlogPost::where('slug', 'hello')->first()?->published_at)->not->toBeNull();
});

it('footer links to the blog only when a published post exists', function () {
    Cache::flush();
    $this->get('/en')->assertOk()->assertDontSee('/en/blog');
    BlogPost::create(['slug' => 'f', 'title' => ['en' => 'F'], 'is_active' => true, 'published_at' => now()->subMinute()]);
    Cache::flush();
    $this->get('/en')->assertOk()->assertSee('/en/blog', false);
});

it('saves a cover image and a meta title from the blog form, shows the cover on the blog list and the post, and uses both in the share tags', function () {
    Storage::fake('media');
    // the upload is stored as it comes: encoding to AVIF is ImageUploadService's own job (ImageOptimizationTest) and needs an encoder this test does not
    $this->app->bind(ImageUploadService::class, fn () => new class extends ImageUploadService
    {
        public function store(UploadedFile $file, string $dir): array
        {
            self::disk()->put($path = "catalog/$dir/".$file->hashName(), $file->getContent());

            return ['path' => $path, 'thumb_path' => $path];
        }
    });
    $this->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');
    $post = fn () => BlogPost::query()->where('slug', 'gift-ideas')->sole();
    $form = ['slug' => 'gift-ideas', 'title' => ['ar' => 'أفكار هدايا'], 'content' => ['ar' => 'x'], 'is_active' => 1];

    // without a cover: the tinted band, the default share image, the post title
    $this->postJson('/admin/blog-posts', $form)->assertSuccessful();
    $this->get('/ar/blog')->assertOk()->assertDontSee('data-blog-cover', false);
    $this->get('/ar/blog/gift-ideas')->assertOk()->assertDontSee('data-blog-cover', false)->assertSee('<title>أفكار هدايا | ', false);

    $this->post('/admin/blog-posts/'.$post()->id, ['_method' => 'PUT', 'meta_title' => ['ar' => 'أحلى أفكار الهدايا'], 'cover' => UploadedFile::fake()->image('cover.jpg', 1200, 630)] + $form,
        ['Accept' => 'application/json'])->assertOk();
    $cover = $post()->cover_image;
    Storage::disk('media')->assertExists($cover);
    expect($cover)->toStartWith('catalog/blog/')->and(app(SeoMetaService::class)->values('blog_post', $post()->id)['meta_title'])->toBe(['ar' => 'أحلى أفكار الهدايا']);
    $this->get('/admin/blog-posts/'.$post()->id.'/edit')->assertOk()->assertSee('أحلى أفكار الهدايا')->assertSee($post()->cover_url, false);
    $this->get('/ar/blog')->assertOk()->assertSee('src="'.$post()->cover_url.'"', false);
    $this->get('/ar/blog/gift-ideas')->assertOk()->assertSee('src="'.$post()->cover_url.'"', false)
        ->assertSee('<meta property="og:image" content="'.app(ImageUploadService::class)->shareUrl($post()->cover_url).'">', false)   // the cover's JPEG copy
        ->assertSee('<title>أحلى أفكار الهدايا | ', false);

    // a save that carries no cover and no meta title (suggestions, publish) keeps both
    app(BlogPostService::class)->update($post(), EntityDtos::blogPost($post(), ['is_active' => false]));
    expect($post()->cover_image)->toBe($cover)->and(app(SeoMetaService::class)->values('blog_post', $post()->id)['meta_title'])->toBe(['ar' => 'أحلى أفكار الهدايا']);

    // removing the cover and clearing the meta title in the form; deleting a post with a cover deletes the file
    $this->putJson('/admin/blog-posts/'.$post()->id, ['remove_cover' => 1, 'meta_title' => ['ar' => '']] + $form)->assertOk();
    Storage::disk('media')->assertMissing($cover);
    expect($post()->cover_image)->toBeNull()->and(app(SeoMetaService::class)->values('blog_post', $post()->id)['meta_title'])->toBe([]);
    $this->post('/admin/blog-posts/'.$post()->id, ['_method' => 'PUT', 'cover' => UploadedFile::fake()->image('c2.png', 600, 600)] + $form, ['Accept' => 'application/json'])->assertOk();
    $second = $post()->cover_image;
    $this->deleteJson('/admin/blog-posts/'.$post()->id)->assertOk();
    Storage::disk('media')->assertMissing($second);
});

it('refuses a cover that is not an image', function () {
    Storage::fake('media');
    $this->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');

    $this->post('/admin/blog-posts', ['slug' => 'x', 'title' => ['ar' => 'x'], 'cover' => UploadedFile::fake()->create('cover.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('cover');
    expect(BlogPost::query()->where('slug', 'x')->exists())->toBeFalse();
});

it('keeps the cover of a post when media:prune-orphans deletes the unreferenced files', function () {
    Storage::fake('media');
    $disk = Storage::disk('media');
    foreach ([$cover = 'catalog/blog/2027/01/cover.avif', $orphan = 'catalog/blog/2027/01/left-over.avif'] as $file) {
        $disk->put($file, 'x');
        touch($disk->path($file), time() - 3 * 86400);   // older than the command's minimum age
    }
    BlogPost::create(['slug' => 'gift-ideas', 'title' => ['ar' => 'أفكار هدايا'], 'cover_image' => $cover, 'is_active' => true]);

    $this->artisan('media:prune-orphans')->assertSuccessful();

    $disk->assertExists($cover);
    $disk->assertMissing($orphan);
});
