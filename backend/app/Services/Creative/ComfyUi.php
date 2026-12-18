<?php

namespace App\Services\Creative;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Worker side: drives the ComfyUI server on this computer through its HTTP API. Knows no model, workflow or node:
 * a workflow is an API-format JSON file the owner exported from ComfyUI into config('creative.workflows_dir'), where the values a job
 * may set are written as placeholders: {{prompt}} {{negative}} {{seed}} {{width}} {{height}} {{image}}.
 */
class ComfyUi
{
    public const PLACEHOLDERS = ['prompt', 'negative', 'seed', 'width', 'height', 'image'];

    public function __construct(private ?string $url = null, private ?string $dir = null)
    {
        $this->url = rtrim($url ?? (string) config('creative.comfyui_url'), '/');
        $this->dir = $dir ?? (string) config('creative.workflows_dir');
    }

    /** What this ComfyUI can do right now: version, video memory, the workflow files and the model files it lists. Never throws. */
    public function capabilities(): array
    {
        try {
            $stats = Http::timeout(5)->get($this->url.'/system_stats')->throw()->json();
            $models = [];
            foreach (['checkpoints', 'diffusion_models', 'loras'] as $folder) {
                $models[$folder] = array_slice((array) Http::timeout(5)->get($this->url.'/models/'.$folder)->json(), 0, 50);
            }
            $gpu = (array) data_get($stats, 'devices.0', []);

            return ['online' => true, 'version' => data_get($stats, 'system.comfyui_version'), 'gpu' => $gpu['name'] ?? null,
                'vram_total_mb' => isset($gpu['vram_total']) ? intdiv((int) $gpu['vram_total'], 1048576) : null,
                'vram_free_mb' => isset($gpu['vram_free']) ? intdiv((int) $gpu['vram_free'], 1048576) : null,
                'workflows' => $this->workflows(), 'models' => $models];
        } catch (\Throwable) {
            return ['online' => false, 'workflows' => $this->workflows()];
        }
    }

    /** @return list<array{name:string,kind:string,accepts:list<string>}> */
    public function workflows(): array
    {
        $out = [];
        foreach (glob($this->dir.'/*.json') ?: [] as $file) {
            $json = (string) file_get_contents($file);
            $nodes = json_decode($json, true);
            if (! is_array($nodes) || ! preg_match('/^[A-Za-z0-9_-]{1,80}$/', $name = basename($file, '.json'))) {
                continue;
            }
            $types = implode(' ', array_filter(array_column($nodes, 'class_type'), 'is_string'));
            $out[] = ['name' => $name, 'kind' => preg_match('/video|webm|animat/i', $types) ? 'video' : 'image',
                'accepts' => array_values(array_filter(self::PLACEHOLDERS, fn ($p) => str_contains($json, '{{'.$p.'}}')))];
        }

        return $out;
    }

    /**
     * Runs the job's workflow and downloads every file it saved into $outDir.
     *
     * @param  array<string,mixed>  $input  the job input (workflow, prompt, negative_prompt, width, height, seed)
     * @return array{files:list<string>,seed:int}
     */
    public function run(array $input, string $outDir, ?string $sourceImage = null): array
    {
        $name = (string) ($input['workflow'] ?? '');
        $file = $this->dir.'/'.$name.'.json';
        if (! preg_match('/^[A-Za-z0-9_-]{1,80}$/', $name) || ! is_file($file)) {
            throw new RuntimeException("No workflow file named {$name}.json on this computer.");
        }
        $json = (string) file_get_contents($file);
        $vars = ['prompt' => (string) ($input['prompt'] ?? ''), 'negative' => (string) ($input['negative_prompt'] ?? ''), 'seed' => (int) ($input['seed'] ?? random_int(1, 2 ** 48)),
            'width' => (int) ($input['width'] ?? 1024), 'height' => (int) ($input['height'] ?? 1024)];
        if (str_contains($json, '{{image}}')) {
            if (! $sourceImage) {
                throw new RuntimeException("The workflow {$name} needs a source image: send one in `sources`.");
            }
            $vars['image'] = (string) Http::timeout(120)->attach('image', (string) file_get_contents($sourceImage), basename($sourceImage))
                ->post($this->url.'/upload/image', ['overwrite' => 'true'])->throw()->json('name');
        }

        $queued = Http::timeout(30)->post($this->url.'/prompt', ['prompt' => self::fill((array) json_decode($json, true), $vars)]);
        if (! ($id = $queued->json('prompt_id'))) {
            throw new RuntimeException('ComfyUI refused the workflow: '.mb_substr((string) $queued->body(), 0, 600));
        }
        $deadline = time() + (int) config('creative.comfyui_timeout');
        do {
            sleep(1);
            $history = Http::timeout(30)->get($this->url.'/history/'.$id)->json($id);
        } while (! $history && time() < $deadline);
        if (! $history) {
            Http::timeout(10)->post($this->url.'/interrupt');
            throw new RuntimeException('ComfyUI did not finish in time.');
        }
        if (data_get($history, 'status.status_str') === 'error') {
            $message = collect((array) data_get($history, 'status.messages'))->firstWhere(0, 'execution_error')[1]['exception_message'] ?? 'unknown error';
            throw new RuntimeException('ComfyUI failed: '.mb_substr((string) $message, 0, 600));
        }

        $files = [];
        foreach ((array) ($history['outputs'] ?? []) as $output) {
            foreach ((array) $output as $items) {
                foreach ((array) $items as $item) {
                    if (! is_array($item) || ! isset($item['filename']) || ($item['type'] ?? '') !== 'output') {
                        continue;
                    }
                    $path = $outDir.'/'.count($files).'_'.basename((string) $item['filename']);
                    Http::timeout(300)->sink($path)->get($this->url.'/view', ['filename' => $item['filename'], 'subfolder' => $item['subfolder'] ?? '', 'type' => 'output'])->throw();
                    $files[] = $path;
                }
            }
        }
        if (! $files) {
            throw new RuntimeException('The workflow finished but saved no file.');
        }

        return ['files' => $files, 'seed' => $vars['seed']];
    }

    /**
     * Puts the job's values where the workflow has placeholders. A value that is exactly one placeholder keeps the value's type
     * (width stays a number); a placeholder inside a longer text is replaced as text.
     *
     * @param  array<string,mixed>  $workflow
     * @param  array<string,string|int>  $vars
     */
    public static function fill(array $workflow, array $vars): array
    {
        array_walk_recursive($workflow, function (&$value) use ($vars) {
            if (! is_string($value) || ! str_contains($value, '{{')) {
                return;
            }
            foreach ($vars as $key => $replacement) {
                if ($value === '{{'.$key.'}}') {
                    $value = $replacement;

                    return;
                }
                $value = str_replace('{{'.$key.'}}', (string) $replacement, $value);
            }
        });

        return $workflow;
    }
}
