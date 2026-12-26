<?php

namespace App\Services;

use App\Models\Image;
use App\Services\Images\ImageOptimizer;
use App\Services\Images\InvalidImageException;
use App\Support\MediaPaths;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Format;

/** Stores uploads on the `media` (CDN) disk as AVIF (profile-sized, <= the profile byte limit) + 400px AVIF thumbnail, (AVIF only; a WebP fallback sibling is written only when IMAGE_WEBP_FALLBACK=true). Names = content hash + random suffix (unique per upload => immutable for CDN caching and never shared between two owners, so deleting one owner's file cannot break another), namespaced catalog/ (files uploaded before the single-store conversion keep their stored paths). All encoding lives in Images\ImageOptimizer. */
class ImageUploadService
{
    public function __construct(private ?ImageOptimizer $optimizer = null)
    {
        $this->optimizer ??= new ImageOptimizer;
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(config('media.disk'));
    }

    /** Every new upload lives under catalog/. */
    private function namespace(): string
    {
        return 'catalog/';
    }

    /**
     * @return array{path:string,thumb_path:string}
     *
     * @throws ValidationException when the file is not a safe, supported static image
     */
    public function store(UploadedFile $file, string $dir): array
    {
        $profile = config("images.dirs.$dir", 'default');
        try {
            $main = $this->optimizer->optimize($file->getRealPath(), $profile);
            $thumb = $this->optimizer->optimize($file->getRealPath(), 'thumb');
            $small = [];
            foreach (MediaPaths::WIDTHS as $width) {
                $small[$width] = $this->optimizer->optimize($file->getRealPath(), "thumb_$width");
            }
            $fallback = config('images.webp_fallback') ? [
                $this->optimizer->optimize($file->getRealPath(), $profile, Format::WEBP),
                $this->optimizer->optimize($file->getRealPath(), 'thumb', Format::WEBP),
            ] : [];
        } catch (InvalidImageException $e) {
            throw ValidationException::withMessages(['image' => $e->getMessage()]);
        }
        foreach ([$main, $thumb, ...array_values($small)] as $r) {
            $r->withinLimit() || Log::warning('image.over_limit', ['dir' => $dir, 'bytes' => $r->size(), 'limit' => $r->limit, 'quality' => $r->quality, 'scale' => $r->scale]);
        }

        $dir = $this->namespace().trim($dir, '/').'/'.date('Y/m');
        $name = substr(hash('sha256', $main->bytes), 0, 32).'-'.Str::lower(Str::random(8)); // unique per upload: safe for `immutable` caching, never shared between owners
        $files = ["$dir/$name.avif" => $main->bytes, "$dir/{$name}_thumb.avif" => $thumb->bytes];
        foreach ($small as $width => $r) {
            $files["$dir/{$name}_w$width.avif"] = $r->bytes;
        }
        if ($fallback) {
            $files["$dir/$name.webp"] = $fallback[0]->bytes;
            $files["$dir/{$name}_thumb.webp"] = $fallback[1]->bytes;
        }

        $disk = self::disk();
        try {
            foreach ($files as $path => $bytes) {
                $disk->put($path, $bytes) || throw new \RuntimeException("Could not write $path");
            }
        } catch (\Throwable $e) {
            $disk->delete(array_keys($files)); // never leave half a family behind
            throw $e;
        }

        return ['path' => "$dir/$name.avif", 'thumb_path' => "$dir/{$name}_thumb.avif"];
    }

    /** Store a single file for a plain column (logo/category image); returns path. */
    public function storeSingle(UploadedFile $file, string $dir, ?string $old = null): string
    {
        $path = $this->store($file, $dir)['path']; // store first: a failing upload must not cost the old file
        $this->deletePath($old);

        return $path;
    }

    /** Attach uploaded files to any model using HasImages. @param  UploadedFile[]  $files  @param  int|null  $afterOrder  continue after this sort_order (products: the order is shared with their videos) */
    public function attach(Model $model, array $files, string $dir = 'products', ?int $afterOrder = null): void
    {
        $order = $afterOrder ?? (int) $model->images()->max('sort_order');
        foreach ($files as $file) {
            $model->images()->create($this->store($file, $dir) + ['sort_order' => ++$order]);
        }
    }

    /**
     * Copy a stored image (every size of it) under a new name: two owners never share a file, so deleting one cannot break the other.
     *
     * @return array{path:string,thumb_path:?string}
     */
    public function copy(Image $image, string $dir): array
    {
        $disk = self::disk();
        $from = MediaPaths::stem($image->path);
        $to = $this->namespace().trim($dir, '/').'/'.date('Y/m').'/'.preg_replace('/-[a-z0-9]{8}$/', '', basename($from)).'-'.Str::lower(Str::random(8));
        foreach (array_unique([...MediaPaths::family($image->path), ...MediaPaths::family($image->thumb_path)]) as $file) {
            if ($disk->exists($file) && ! $disk->copy($file, $to.substr($file, strlen(MediaPaths::stem($file))))) {
                throw new \RuntimeException("Could not copy $file");
            }
        }
        $moved = fn (?string $path) => $path ? $to.substr($path, strlen(MediaPaths::stem($path))) : null;
        if (! $disk->exists($moved($image->path))) {
            throw ValidationException::withMessages(['image_id' => __('admin.variant_image.missing')]);
        }

        return ['path' => $moved($image->path), 'thumb_path' => $moved($image->thumb_path)];
    }

    /** @param  int[]  $ids */
    public function removeByIds(Model $model, array $ids): void
    {
        $model->images()->whereIn('id', $ids)->get()->each(fn (Image $i) => $this->delete($i));
    }

    public function delete(Image $image): void
    {
        $this->deletePath($image->path);
        $this->deletePath($image->thumb_path);
        $image->delete();
    }

    public function deletePath(?string $path): void
    {
        if ($path) {
            self::disk()->delete([...MediaPaths::family($path), MediaPaths::shareOf($path)]);
        }
    }

    /**
     * Link previews (WhatsApp, X, LinkedIn) do not read AVIF: a stored AVIF / WebP image gets a JPEG copy beside it the first time a page names it
     * as its preview image, and the copy's URL is returned. Any other URL (another host, already JPEG / PNG) and an image that cannot be read come
     * back unchanged.
     */
    public function shareUrl(string $url): string
    {
        $base = config('media.url').'/';
        $path = str_starts_with($url, $base) ? substr($url, strlen($base)) : '';
        if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), MediaPaths::EXTENSIONS, true)) {
            return $url;
        }
        $copy = MediaPaths::shareOf($path);
        try {
            if (! self::disk()->exists($copy)) {
                $main = MediaPaths::stem($path).'.'.pathinfo($path, PATHINFO_EXTENSION);   // a thumbnail is shared as its full-size image
                $from = self::disk()->exists($main) ? $main : $path;
                if (! self::disk()->exists($from) || ! self::disk()->put($copy, $this->optimizer->toJpeg(self::disk()->path($from)))) {
                    return $url;
                }
            }
        } catch (\Throwable) {
            return $url;   // not decodable on this server: the page keeps the image it has
        }

        return media_url($copy);
    }
}
