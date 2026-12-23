<?php

namespace App\Jobs;

use App\Models\ImageDiscovery;
use App\Services\ImageDiscovery\ImageDiscoveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * One step of an image discovery run (ImageDiscoveryService::step, docs/IMAGE_DISCOVERY.md). Each step is one web search, one picture
 * download or one model call, so it stays under the default worker timeout (60 s) and the queue's retry_after (90 s); the steps a step
 * returns are queued as a chain. Never retried: a step that dies marks the run failed and the pictures scored so far stay.
 */
class DiscoverProductImagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $discoveryId, public string $step, public mixed $arg = null) {}

    public function handle(ImageDiscoveryService $discoveries): void
    {
        if (! ($discovery = ImageDiscovery::query()->find($this->discoveryId)) || $discovery->status === 'failed') {
            return;
        }
        $next = array_map(fn (array $s) => new self($this->discoveryId, $s[0], $s[1]), $discoveries->step($discovery, $this->step, $this->arg));
        if ($next !== []) {
            Bus::chain($next)->dispatch();
        }
    }

    public function failed(?Throwable $e): void
    {
        ImageDiscovery::query()->whereKey($this->discoveryId)->update(['status' => 'failed']);
    }
}
