<?php

// Variants tab: a saved variant's picture is stored on its own, from an upload or from the pictures already uploaded for the product.

use App\Models\Admin;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\BarcodeService;
use App\Services\ImageUploadService;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Cache::flush();
    Storage::fake(config('media.disk'));
    $this->withoutVite();
    $this->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');
    $this->make = function (string $slug) {
        $p = Product::create(['type' => 'variable', 'name' => ['en' => $slug, 'ar' => 'صنف'], 'description' => ['en' => 'D'], 'slug' => $slug, 'sku' => $slug]);
        $v = ProductVariant::create(['product_id' => $p->id, 'combination_hash' => '1', 'sku' => "$slug-1", 'is_active' => true, 'barcode' => app(BarcodeService::class)->generateUnique()]);

        return [$p, $v];
    };
    // image rows + files written by hand: no encoding needed
    $this->image = function ($owner, string $name) {
        foreach (['.avif', '_thumb.avif', '_w128.avif'] as $end) {
            ImageUploadService::disk()->put("catalog/products/$name$end", $name.$end);
        }

        return $owner->images()->create(['path' => "catalog/products/$name.avif", 'thumb_path' => "catalog/products/{$name}_thumb.avif", 'sort_order' => 1]);
    };
    [$this->product, $this->variant] = ($this->make)('one');
    $this->url = "/admin/products/{$this->product->id}/variants/{$this->variant->id}/image";
});

it('puts a copy of a gallery picture on the variant in place of its old one, and deleting the gallery picture leaves the copy', function () {
    $disk = ImageUploadService::disk();
    $gallery = ($this->image)($this->product, 'front');
    $old = ($this->image)($this->variant, 'old');

    $this->postJson($this->url, ['image_id' => $gallery->id])->assertOk()->assertJsonPath('message', __('admin.variant_image.saved'));

    $new = $this->variant->images()->sole();
    expect($new->path)->not->toBe($gallery->path)->and($disk->get($new->path))->toBe('front.avif')
        ->and($disk->get($new->thumb_path))->toBe('front_thumb.avif')
        ->and($old->fresh())->toBeNull()->and($disk->exists($old->path))->toBeFalse()
        ->and($gallery->fresh())->not->toBeNull();

    app(ImageUploadService::class)->delete($gallery->fresh());
    expect($disk->exists($new->path))->toBeTrue()->and($disk->exists($new->thumb_path))->toBeTrue();
});

it('keeps the variant picture when the chosen one is of another product, missing on disk, or not an image', function () {
    [$other, $otherVariant] = ($this->make)('two');
    $old = ($this->image)($this->variant, 'old');
    $foreign = ($this->image)($other, 'foreign');
    $lost = $this->product->images()->create(['path' => 'catalog/products/lost.avif', 'thumb_path' => null, 'sort_order' => 1]);

    $this->postJson($this->url, ['image_id' => $foreign->id])->assertNotFound();
    $this->postJson($this->url, ['image_id' => $lost->id])->assertUnprocessable()->assertJsonValidationErrors('image_id');
    $this->postJson($this->url, [])->assertUnprocessable();
    $this->postJson($this->url, ['image' => UploadedFile::fake()->create('a.pdf', 5, 'application/pdf')])->assertUnprocessable()->assertJsonValidationErrors('image');
    $this->postJson("/admin/products/{$this->product->id}/variants/{$otherVariant->id}/image", ['image_id' => $lost->id])->assertNotFound();

    expect($this->variant->images()->sole()->id)->toBe($old->id)->and(ImageUploadService::disk()->exists($old->path))->toBeTrue();
});

it('needs the edit permission', function () {
    $staff = Admin::create(['name' => 'S', 'email' => 's@egy.test', 'password' => 'password', 'is_active' => true]);
    $staff->givePermissionTo('products.view');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs($staff->fresh(), 'admin')->postJson($this->url, ['image_id' => ($this->image)($this->product, 'front')->id])->assertForbidden();
});

it('opens a gallery picture in the preview and keeps removal on its own checkbox', function () {
    $image = ($this->image)($this->product, 'front');

    $this->get("/admin/products/{$this->product->id}/edit")->assertOk()
        ->assertSee('data-image-preview="'.$image->url.'"', false)
        ->assertSee('name="remove_images[]" value="'.$image->id.'"', false)
        ->assertSee('id="image-preview"', false)
        ->assertSee('data-variant-image-pick="'.$image->id.'"', false)
        ->assertSee('data-save-url="'.route('admin.products.variants.image', [$this->product, $this->variant]).'"', false);
});

it('stores an uploaded picture at once', function () {
    $old = ($this->image)($this->variant, 'old');
    $this->partialMock(ImageUploadService::class, fn ($mock) => $mock->shouldReceive('store')->once()->andReturn(['path' => 'catalog/variants/new.avif', 'thumb_path' => 'catalog/variants/new_thumb.avif'])); // no encoding here

    $this->postJson($this->url, ['image' => UploadedFile::fake()->image('a.jpg', 60, 60)])->assertOk();

    expect($this->variant->images()->sole()->path)->toBe('catalog/variants/new.avif')->and($old->fresh())->toBeNull();
});
