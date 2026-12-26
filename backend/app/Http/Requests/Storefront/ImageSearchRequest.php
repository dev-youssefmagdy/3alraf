<?php

namespace App\Http\Requests\Storefront;

use App\Services\ImageSearch\EmbedderUnavailableException;
use App\Services\ImageSearch\InvalidImageException;
use App\Services\Storefront\CatalogSearch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Search by photo of the shop (web and mobile API): one attached or freshly taken picture. It is read from PHP's temp file and never stored. */
class ImageSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['image' => ['required', 'file', 'max:'.(int) config('image_search.max_upload_kb', 10240), 'mimetypes:image/jpeg,image/png,image/webp,image/avif']];
    }

    public function messages(): array
    {
        return ['image.max' => __('store.photo.too_large'), 'image.uploaded' => __('store.photo.too_large'), 'image.*' => __('store.photo.bad_file')];
    }

    /** Runs the search; a photo that cannot be read is a 422, a recognition service that does not answer a 503. */
    public function token(CatalogSearch $search): string
    {
        try {
            return $search->rememberImage($this->file('image'));
        } catch (InvalidImageException) {
            throw ValidationException::withMessages(['image' => __('store.photo.bad_file')]);
        } catch (EmbedderUnavailableException $e) {
            report($e);
            throw new HttpException(503, __('store.photo.down'), $e);
        }
    }
}
