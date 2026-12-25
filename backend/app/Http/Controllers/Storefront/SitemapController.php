<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use App\Models\Brand;
use App\Models\Bundle;
use App\Models\Category;
use App\Models\CustomPage;
use App\Models\Product;
use App\Models\StaticPage;

/** `/sitemap.xml` of the shop (main host): every locale, hreflang alternates (xhtml:link) and product images. */
class SitemapController extends Controller
{
    public function __invoke()
    {
        $locales = (array) setting('locales', [config('app.locale')]);
        $default = setting('default_locale') ?: config('app.locale');
        $urls = [];
        $add = function (string $route, array $params, ?string $mod = null, array $images = []) use ($locales, $default, &$urls) {
            $alts = [];
            foreach ($locales as $l) {
                $alts[$l] = route($route, ['locale' => $l] + $params);
            }
            $alts['x-default'] = route($route, ['locale' => $default] + $params);
            foreach ($locales as $l) {
                $urls[] = ['loc' => $alts[$l], 'mod' => $mod, 'alts' => $alts, 'images' => $images];
            }
        };
        $add('storefront.home', []);
        $add('storefront.products.index', []);
        $add('storefront.brands.index', []);
        $add('storefront.affiliate.register', []); // public affiliate program page
        if (Bundle::where('is_active', true)->exists()) {
            $add('storefront.bundles.index', []);
        }
        // a category or brand with nothing to sell is an empty listing (noindex): left out
        $sellable = fn ($p) => $p->where('is_active', true)->whereNotNull('price');
        $filled = Category::where('is_active', true)->whereHas('products', $sellable)->pluck('path');
        foreach (Category::where('is_active', true)->get(['slug', 'path', 'updated_at']) as $c) {
            if ($filled->contains(fn ($p) => $p === $c->path || str_starts_with($p, $c->path.'/'))) {
                $add('storefront.category.show', ['slug' => $c->slug], $c->updated_at?->toDateString());
            }
        }
        foreach (Brand::where('is_active', true)->whereHas('products', $sellable)->get(['slug', 'updated_at']) as $b) {
            $add('storefront.brand.show', ['slug' => $b->slug], $b->updated_at?->toDateString());
        }
        foreach (Product::where('is_active', true)->whereNotNull('price')->with('images')->get(['id', 'slug', 'name', 'updated_at']) as $p) {
            $imgs = $p->images->take(5)->map(fn ($i) => ['loc' => $i->url, 'title' => $p->name])->all();
            $add('storefront.product.show', ['slug' => $p->slug], $p->updated_at?->toDateString(), $imgs);
        }
        foreach (Bundle::where('is_active', true)->get(['slug', 'updated_at']) as $b) {
            $add('storefront.bundle.show', ['slug' => $b->slug], $b->updated_at?->toDateString());
        }
        foreach (StaticPage::where('is_active', true)->get(['slug', 'updated_at']) as $p) {
            $add('storefront.pages.show', ['slug' => $p->slug], $p->updated_at?->toDateString());
        }
        $posts = BlogPost::published()->get(['slug', 'updated_at']);
        if ($posts->isNotEmpty()) {
            $add('storefront.blog.index', []);
        }
        foreach ($posts as $p) {
            $add('storefront.blog.show', ['slug' => $p->slug], $p->updated_at?->toDateString());
        }
        foreach (CustomPage::where('is_active', true)->get(['slug', 'updated_at']) as $p) {
            $urls[] = ['loc' => url('/'.$p->slug), 'mod' => $p->updated_at?->toDateString(), 'alts' => [], 'images' => []];
        }

        return response()->view('storefront.sitemap', ['urls' => array_slice($urls, 0, 50000)])->header('Content-Type', 'application/xml; charset=UTF-8')->header('Cache-Control', 'public, max-age=3600');
    }
}
