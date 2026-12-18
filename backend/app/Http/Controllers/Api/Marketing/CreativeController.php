<?php

namespace App\Http\Controllers\Api\Marketing;

use App\Http\Controllers\Controller;
use App\Models\CreativeJob;
use App\Services\Creative\CreativeStudio;
use App\Support\Marketing\MarketingResponse as R;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Creative studio API (config/creative.php).
 *   For Claude (MCP):  GET creative/capabilities, GET creative/jobs, GET creative/jobs/{id} (marketing:read), POST creative/jobs and
 *                      POST creative/assets (creative:write; assets = a file made on the owner's computer, uploaded as it is).
 *   For the worker:    POST creative/worker/claim, POST creative/worker/jobs/{id}/complete|fail (creative:work).
 * A job only makes a file. Using it (a social post, a product image, a banner) still goes through a suggestion and the owner's approval.
 */
class CreativeController extends Controller
{
    public function __construct(private CreativeStudio $studio) {}

    public function capabilities(): JsonResponse
    {
        $seen = $this->studio->capabilities();
        $warnings = match (true) {
            $seen === null => [R::warning('missing_data', 'No creative worker has connected yet: jobs wait in the queue until `php artisan creative:work` runs on the owner\'s computer.', ['field' => 'worker'])],
            ! $seen['online'] => [R::warning('worker_offline', 'The creative worker is not running now: jobs wait in the queue until it starts.')],
            default => [],
        };

        return R::ok(['worker' => $seen, 'video_presets' => config('creative.video_presets'), 'queued' => CreativeJob::query()->where('status', 'queued')->count(),
            'running' => CreativeJob::query()->where('status', 'running')->count()], $warnings);
    }

    public function index(Request $r): JsonResponse
    {
        $v = validator($r->all(), ['status' => ['nullable', Rule::in(['queued', 'running', 'succeeded', 'failed', 'cancelled'])], 'kind' => ['nullable', Rule::in(['image', 'video'])],
            'product_id' => ['nullable', 'integer', 'min:1'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('marketing.per_page_max', 100)]]);
        if ($v->fails()) {
            return R::error(422, 'validation_failed', (string) $v->errors()->first(), $v->errors()->toArray());
        }

        return R::page($this->studio->jobs($v->validated(), (int) ($v->validated()['per_page'] ?? config('marketing.per_page_default', 25))), $this->studio->row(...));
    }

    public function show(int $id): JsonResponse
    {
        $job = CreativeJob::query()->find($id);

        return $job ? R::ok($this->studio->row($job)) : R::error(404, 'not_found');
    }

    public function store(Request $r): JsonResponse
    {
        $own = function (string $attribute, mixed $value, \Closure $fail) {
            CreativeStudio::ownMedia($value) || $fail('Must be a file of this store\'s own media (a product image or a finished creative asset).');
        };
        $rules = [
            'kind' => ['required', Rule::in(['image', 'video'])], 'title' => ['required', 'string', 'min:3', 'max:200'], 'product_id' => ['nullable', 'integer', 'exists:products,id'],
            // ComfyUI: a workflow the worker has, filled with the prompt
            'workflow' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,80}$/'], 'prompt' => ['required_with:workflow', 'nullable', 'string', 'max:2000'],
            'negative_prompt' => ['nullable', 'string', 'max:2000'], 'width' => ['nullable', 'integer', 'min:256', 'max:2048'], 'height' => ['nullable', 'integer', 'min:256', 'max:2048'],
            'seed' => ['nullable', 'integer', 'min:0'],
            // FFmpeg: store media put together (slideshow video, or text on one image)
            'preset' => ['required_without:workflow', 'nullable', Rule::in(array_keys((array) config('creative.video_presets')))],
            'sources' => ['required_without:workflow', 'nullable', 'array', 'min:1', 'max:10'], 'sources.*' => ['string', 'max:1000', $own],
            'seconds_per_item' => ['nullable', 'numeric', 'min:1', 'max:10'],
            'texts' => ['nullable', 'array', 'max:6'], 'texts.*.text' => ['required', 'string', 'max:120'], 'texts.*.position' => ['nullable', Rule::in(['top', 'center', 'bottom'])],
            'texts.*.from' => ['nullable', 'numeric', 'min:0', 'max:120'], 'texts.*.to' => ['nullable', 'numeric', 'min:0', 'max:120'],
            'audio' => ['nullable', 'string', 'max:1000', $own], 'logo' => ['nullable', 'boolean'],
            // the QR code laid on the result: one the store generated (`qr.image` of a product, variant, bundle or category); default = the job's product
            'qr' => ['nullable', 'string', 'max:1000', Rule::exists('qr_codes', 'path')->whereNull('affiliate_id')],
        ];
        // `qr` arrives as the image URL the catalog tools return; it is checked and stored as the media path
        $qrBase = rtrim(Storage::disk('media')->url(''), '/').'/';
        $r->merge(['qr' => is_string($r->input('qr')) && str_starts_with($r->input('qr'), $qrBase) ? substr($r->input('qr'), strlen($qrBase)) : $r->input('qr')]);
        $v = validator($r->all(), $rules);
        $v->after(function ($v) use ($r, $rules) {
            foreach (array_keys(array_diff_key($r->all(), $rules)) as $unknown) {
                $v->errors()->add($unknown, 'Unknown field.');
            }
            $known = $this->studio->workflows();
            if ($r->filled('workflow') && $known && ! in_array($r->input('workflow'), $known, true)) {
                $v->errors()->add('workflow', 'The worker has no workflow with this name. Available: '.implode(', ', $known).'.');
            }
            if (! $r->filled('workflow') && $r->input('kind') === 'image' && count((array) $r->input('sources')) > 1) {
                $v->errors()->add('sources', 'An image job without a workflow takes exactly one source image.');
            }
        });
        if ($v->fails()) {
            return R::error(422, 'validation_failed', (string) $v->errors()->first(), $v->errors()->toArray());
        }
        $job = $this->studio->create($v->validated(), $this->tokenId($r));
        if (is_string($job)) {
            return R::error(429, $job, 'Too many creative jobs are waiting. Let the queue finish first.');
        }
        $online = (bool) data_get($this->studio->capabilities(), 'online');

        return R::ok($this->studio->row($job), $online ? [] : [R::warning('worker_offline', 'The creative worker is not running now: the job waits in the queue until it starts.')], status: 201);
    }

    /** POST creative/assets (creative:write, multipart): one finished image / video made locally, added to the asset library. */
    public function upload(Request $r): JsonResponse
    {
        $v = validator($r->all(), ['file' => ['required', 'file', 'mimetypes:image/png,image/jpeg,image/webp,video/mp4', 'max:'.(int) config('creative.max_upload_kb')],
            'title' => ['required', 'string', 'min:3', 'max:200'], 'product_id' => ['nullable', 'integer', 'exists:products,id']]);
        if ($v->fails()) {
            return R::error(422, 'validation_failed', (string) $v->errors()->first(), $v->errors()->toArray());
        }

        return R::ok($this->studio->row($this->studio->upload($r->file('file'), $r->input('title'), $r->filled('product_id') ? (int) $r->input('product_id') : null, $this->tokenId($r))), status: 201);
    }

    public function claim(Request $r): JsonResponse
    {
        $v = validator($r->all(), ['worker' => ['required', 'string', 'max:80'], 'capabilities' => ['nullable', 'array']]);
        if ($v->fails() || strlen((string) json_encode($r->input('capabilities'))) > 30000) {
            return R::error(422, 'validation_failed', (string) ($v->errors()->first() ?: 'capabilities is too large'));
        }
        $job = $this->studio->claim($r->input('worker'), (array) $r->input('capabilities', []), $this->tokenId($r));

        return R::ok($job ? $this->studio->row($job) : null);
    }

    public function complete(Request $r, int $id): JsonResponse
    {
        if (! ($job = $this->studio->held($id, $this->tokenId($r)))) {
            return R::error(404, 'not_found');
        }
        $v = validator($r->all(), ['files' => ['required', 'array', 'min:1', 'max:4'], 'files.*' => ['file', 'mimetypes:image/png,image/jpeg,image/webp,video/mp4', 'max:'.(int) config('creative.max_upload_kb')],
            'meta' => ['nullable', 'json', 'max:4000']]);
        if ($v->fails()) {
            return R::error(422, 'validation_failed', (string) $v->errors()->first(), $v->errors()->toArray());
        }

        return R::ok($this->studio->row($this->studio->complete($job, $r->file('files'), (array) json_decode((string) $r->input('meta', '{}'), true))));
    }

    public function fail(Request $r, int $id): JsonResponse
    {
        if (! ($job = $this->studio->held($id, $this->tokenId($r)))) {
            return R::error(404, 'not_found');
        }

        return R::ok($this->studio->row($this->studio->fail($job, (string) $r->input('error', 'Unknown error'))));
    }

    private function tokenId(Request $r): ?int
    {
        return $r->attributes->get('marketing_token')?->id;
    }
}
