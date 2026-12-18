<?php

namespace App\Console\Commands;

use App\Services\Creative\ComfyUi;
use App\Services\Creative\FfmpegEngine;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * The creative worker. Runs on the computer that has the GPU (the owner's PC), not on the store's server: it asks the store for the next
 * creative job, does it with the local ComfyUI or FFmpeg, and uploads the result. One job at a time. Needs in .env:
 * CREATIVE_API_URL (the store's …/api/internal/marketing) and CREATIVE_API_TOKEN (a marketing token with the scope creative:work).
 */
class CreativeWork extends Command
{
    protected $signature = 'creative:work {--once : Do at most one job, then stop} {--sleep=5 : Seconds between polls when the queue is empty}';

    protected $description = 'Take creative studio jobs from the store and do them with the local ComfyUI / FFmpeg';

    public function handle(ComfyUi $comfy, FfmpegEngine $ffmpeg): int
    {
        if (! config('creative.api_token')) {
            $this->error('Set CREATIVE_API_TOKEN (a marketing token with the scope creative:work) in .env.');

            return self::FAILURE;
        }
        do {
            try {
                $job = $this->api()->post('creative/worker/claim', ['worker' => gethostname() ?: 'worker',
                    'capabilities' => ['comfyui' => $comfy->capabilities(), 'ffmpeg' => $ffmpeg->capabilities()]])->throw()->json('data');
            } catch (\Throwable $e) {
                $this->warn('Store not reachable: '.$e->getMessage());
                $job = null;
            }
            if ($job) {
                $this->work($job, $comfy, $ffmpeg);
            } elseif (! $this->option('once')) {
                sleep(max(1, (int) $this->option('sleep')));
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }

    /** @param  array<string,mixed>  $job */
    private function work(array $job, ComfyUi $comfy, FfmpegEngine $ffmpeg): void
    {
        $this->info("Job {$job['id']} ({$job['engine']} {$job['kind']}): {$job['title']}");
        $dir = storage_path('app/creative/tmp/'.$job['id'].'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $started = microtime(true);
        try {
            $input = (array) $job['input'];
            $sources = [];
            foreach (array_values((array) ($input['sources'] ?? [])) as $i => $url) {
                $sources[] = $this->download((string) $url, "{$dir}/source{$i}");
            }
            $meta = [];
            if ($job['engine'] === 'comfyui') {
                $made = $comfy->run($input, $dir, $sources[0] ?? null);
                $files = array_slice($made['files'], 0, 4);
                $meta['seed'] = $made['seed'];
            } else {
                $files = [$ffmpeg->run((string) $job['kind'], $input, $sources, isset($input['audio']) ? $this->download((string) $input['audio'], "{$dir}/audio") : null, $dir,
                    ! empty($job['qr']) ? $this->download((string) $job['qr'], "{$dir}/qr") : null)];
            }
            $request = $this->api()->timeout(600);
            foreach ($files as $file) {
                $request = $request->attach('files[]', fopen($file, 'r'), basename($file));
            }
            $request->post("creative/worker/jobs/{$job['id']}/complete", ['meta' => json_encode($meta + ['seconds' => round(microtime(true) - $started, 1)])])->throw();
            $this->info('  done: '.count($files).' file(s)');
        } catch (\Throwable $e) {
            $this->error('  failed: '.$e->getMessage());
            rescue(fn () => $this->api()->post("creative/worker/jobs/{$job['id']}/fail", ['error' => $e->getMessage()]), report: false);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private function download(string $url, string $base): string
    {
        $path = $base.'.'.(preg_match('/\.([a-z0-9]{2,5})$/i', (string) parse_url($url, PHP_URL_PATH), $m) ? strtolower($m[1]) : 'bin');
        Http::timeout(120)->sink($path)->get($url)->throw();

        return $path;
    }

    private function api(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('creative.api_url'), '/'))->withToken((string) config('creative.api_token'))->acceptJson()->timeout(30);
    }
}
