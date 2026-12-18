<?php

namespace App\Services\Creative;

use App\Models\CreativeJob;
use App\Models\Product;
use App\Models\QrCode;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Store side of the creative studio: the job queue, what the worker last reported it can do, and the finished files (media disk,
 * unguessable names, so their HTTPS URL can go straight into a social post or image suggestion). No GPU work happens here.
 */
class CreativeStudio
{
    private const WORKER_KEY = 'creative:worker';

    /** What the worker reported on its last poll, or null when no worker has ever connected. `online` = seen in the last 2 minutes. */
    public function capabilities(): ?array
    {
        $seen = Cache::get(self::WORKER_KEY);

        return is_array($seen) ? $seen + ['online' => now()->diffInSeconds($seen['seen_at'] ?? now()->subDay(), true) < 120] : null;
    }

    /** @return list<string> names of the ComfyUI workflows the worker has, [] when unknown */
    public function workflows(): array
    {
        return array_values(array_filter(array_column((array) data_get($this->capabilities(), 'comfyui.workflows', []), 'name'), 'is_string'));
    }

    /** True when the URL is a file of this store's own public media (the only place a job may read sources from). */
    public static function ownMedia(mixed $url): bool
    {
        return is_string($url) && ! str_contains($url, '..') && str_starts_with($url, rtrim(Storage::disk('media')->url(''), '/').'/');
    }

    /**
     * @param  array<string,mixed>  $v  validated input of POST creative/jobs
     * @return CreativeJob|string the job, or an error code (queue_full)
     */
    public function create(array $v, ?int $tokenId): CreativeJob|string
    {
        if (CreativeJob::query()->where('status', 'queued')->count() >= (int) config('creative.max_queued')) {
            return 'queue_full';
        }
        $input = array_filter(collect($v)->except(['kind', 'title', 'product_id'])->all(), fn ($x) => $x !== null && $x !== []);

        return CreativeJob::create(['kind' => $v['kind'], 'engine' => isset($v['workflow']) ? 'comfyui' : 'ffmpeg', 'status' => 'queued', 'title' => $v['title'],
            'product_id' => $v['product_id'] ?? null, 'input' => $input, 'token_id' => $tokenId]);
    }

    /** @param  array{status?:?string,kind?:?string,product_id?:?int}  $f */
    public function jobs(array $f, int $perPage): LengthAwarePaginator
    {
        return CreativeJob::query()->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['product_id'] ?? null, fn ($q, $v) => $q->where('product_id', $v))->latest('id')->paginate($perPage);
    }

    /**
     * The worker's poll: remember what it can do, then hand it the oldest queued job, but only when nothing is running
     * (one heavy job at a time: the GPU has 8 GB). A running job silent for `stale_minutes` is closed as failed first.
     */
    public function claim(string $worker, array $capabilities, ?int $tokenId): ?CreativeJob
    {
        Cache::put(self::WORKER_KEY, ['worker' => $worker, 'seen_at' => now()->toIso8601String()] + $capabilities, now()->addDays(7));

        return DB::transaction(function () use ($worker, $tokenId) {
            CreativeJob::query()->where('status', 'running')->where('claimed_at', '<', now()->subMinutes((int) config('creative.stale_minutes')))
                ->update(['status' => 'failed', 'error' => 'The worker stopped answering before the job finished.', 'finished_at' => now()]);
            if (CreativeJob::query()->where('status', 'running')->lockForUpdate()->exists()) {
                return null;
            }
            $job = CreativeJob::query()->where('status', 'queued')->oldest('id')->lockForUpdate()->first();
            $job?->update(['status' => 'running', 'worker' => $worker, 'worker_token_id' => $tokenId, 'claimed_at' => now()]);

            return $job;
        });
    }

    /** The running job this worker token holds, or null. */
    public function held(int $id, ?int $tokenId): ?CreativeJob
    {
        return CreativeJob::query()->where('status', 'running')->where('worker_token_id', $tokenId)->find($id);
    }

    /**
     * @param  list<UploadedFile>  $files  already validated (type by content, size)
     * @param  array<string,mixed>  $meta
     */
    public function complete(CreativeJob $job, array $files, array $meta): CreativeJob
    {
        $stored = [];
        foreach ($files as $file) {
            $path = 'creative/'.now()->format('Y/m').'/'.Str::lower(Str::random(40)).'.'.$file->extension();
            Storage::disk('media')->put($path, $file->getContent());
            $stored[] = ['path' => $path, 'url' => Storage::disk('media')->url($path), 'mime' => $file->getMimeType(), 'bytes' => $file->getSize()];
        }
        $job->update(['status' => 'succeeded', 'result' => ['files' => $stored, 'meta' => $meta], 'finished_at' => now()]);

        return $job;
    }

    /** A file made on the owner's computer and uploaded as it is (MCP upload_creative_asset): stored like a finished job, engine `upload`. */
    public function upload(UploadedFile $file, string $title, ?int $productId, ?int $tokenId): CreativeJob
    {
        $job = CreativeJob::create(['kind' => str_starts_with((string) $file->getMimeType(), 'video/') ? 'video' : 'image', 'engine' => 'upload', 'status' => 'running',
            'title' => $title, 'product_id' => $productId, 'input' => ['original_name' => Str::limit($file->getClientOriginalName(), 150)], 'token_id' => $tokenId]);

        return $this->complete($job, [$file], []);
    }

    public function fail(CreativeJob $job, string $error): CreativeJob
    {
        $job->update(['status' => 'failed', 'error' => Str::limit($error, 990), 'finished_at' => now()]);

        return $job;
    }

    /** @return array<string,mixed> */
    public function row(CreativeJob $j): array
    {
        return ['id' => $j->id, 'kind' => $j->kind, 'engine' => $j->engine, 'status' => $j->status, 'title' => $j->title, 'product_id' => $j->product_id,
            'qr' => $this->qr($j), 'input' => $j->input, 'files' => (array) data_get($j->result, 'files', []), 'meta' => data_get($j->result, 'meta'), 'error' => $j->error,
            'created_at' => $j->created_at?->toIso8601String(), 'finished_at' => $j->finished_at?->toIso8601String()];
    }

    /** URL of the store QR code the worker lays on every FFmpeg image / video of this job: the one asked for, else the product's. */
    private function qr(CreativeJob $j): ?string
    {
        if ($path = data_get($j->input, 'qr')) {
            return media_url($path);   // the code the job asked for (variant, bundle, category)
        }

        return $j->product_id
            ? QrCode::query()->where('owner_type', Product::class)->where('owner_id', $j->product_id)->whereNull('affiliate_id')->first()?->file_url
            : null;
    }
}
