<?php

namespace App\Services\Creative;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Worker side: puts store media together with FFmpeg. Images and clips become one video with cross-fades (or one image when the job
 * kind is image), with optional text, logo and music. Text is drawn by headless Chrome into a transparent PNG and laid over the frame,
 * because the installed FFmpeg has no drawtext and Chrome shapes Arabic correctly.
 */
class FfmpegEngine
{
    private const FADE = 0.5;

    /** @return array{available:bool,version:?string,text:bool} */
    public function capabilities(): array
    {
        $ffmpeg = Process::timeout(10)->run([config('creative.ffmpeg_bin'), '-version']);
        $chrome = Process::timeout(10)->run([config('creative.chrome_bin'), '--version']);

        return ['available' => $ffmpeg->successful(), 'version' => $ffmpeg->successful() ? (preg_match('/ffmpeg version (\S+)/', $ffmpeg->output(), $m) ? $m[1] : null) : null,
            'text' => $chrome->successful()];
    }

    /**
     * @param  array<string,mixed>  $input  the job input (preset, seconds_per_item, texts, logo)
     * @param  list<string>  $sources  local image / video files, in order
     * @return string the finished file (mp4, or png when $kind is image)
     */
    public function run(string $kind, array $input, array $sources, ?string $audio, string $outDir, ?string $qr = null): string
    {
        $preset = (array) config('creative.video_presets.'.($input['preset'] ?? ''));
        if (! $preset || ! $sources) {
            throw new RuntimeException('Unknown preset or no source file.');
        }
        [$w, $h, $fps] = [(int) $preset['width'], (int) $preset['height'], (int) $preset['fps']];
        $image = $kind === 'image';
        $sources = $image ? [$sources[0]] : $sources;

        $args = [];
        $durations = [];
        foreach ($sources as $file) {
            if (self::isVideo($file)) {
                $durations[] = $d = max(1.0, min((float) config('creative.max_clip_seconds'), $this->duration($file)));
                array_push($args, '-t', (string) $d, '-i', $file);
            } else {
                $durations[] = $d = (float) ($input['seconds_per_item'] ?? 3);
                $image ? array_push($args, '-i', $file) : array_push($args, '-loop', '1', '-t', (string) $d, '-i', $file);
            }
        }
        $fade = count($sources) > 1 ? self::FADE : 0.0;
        $total = array_sum($durations) - $fade * (count($sources) - 1);

        // each source fills the frame (scaled up, centre-cropped), then they are cross-faded one after another
        $filters = [];
        foreach ($sources as $i => $_) {
            $filters[] = "[{$i}:v]scale={$w}:{$h}:force_original_aspect_ratio=increase,crop={$w}:{$h},setsar=1".($image ? '' : ",fps={$fps}").",format=rgba[s{$i}]";
        }
        $current = 's0';
        $offset = 0.0;
        for ($i = 1; $i < count($sources); $i++) {
            $offset += $durations[$i - 1] - $fade;
            $filters[] = "[{$current}][s{$i}]xfade=transition=fade:duration={$fade}:offset=".round($offset, 3)."[x{$i}]";
            $current = "x{$i}";
        }

        $next = count($sources);
        foreach (array_values((array) ($input['texts'] ?? [])) as $j => $text) {
            $png = $this->textPng((string) $text['text'], (string) ($text['position'] ?? 'bottom'), $w, $h, "{$outDir}/text{$j}");
            array_push($args, '-loop', '1', '-i', $png);
            $from = (float) ($text['from'] ?? 0);
            $to = (float) ($text['to'] ?? $total);
            $filters[] = "[{$next}:v]scale={$w}:{$h}[t{$j}]";
            $filters[] = "[{$current}][t{$j}]overlay=0:0".($image ? '' : ":enable='between(t,{$from},{$to})'")."[o{$j}]";
            $current = "o{$j}";
            $next++;
        }
        if (! empty($input['logo']) && is_file((string) config('creative.logo'))) {
            array_push($args, '-loop', '1', '-i', (string) config('creative.logo'));
            $filters[] = "[{$next}:v]scale=".(int) round($w * 0.16).':-1[lg]';
            $filters[] = "[{$current}][lg]overlay=W-w-40:40[lo]";
            $current = 'lo';
            $next++;
        }
        if ($qr && is_file($qr)) {
            // the promoted item's own QR code (it has its white quiet zone), bottom-left, a fifth of the width so a phone can scan it
            array_push($args, '-loop', '1', '-i', $qr);
            $filters[] = "[{$next}:v]scale=".(int) round($w * 0.22).':-1[qr]';
            $filters[] = "[{$current}][qr]overlay=40:H-h-40[qo]";
            $current = 'qo';
            $next++;
        }
        $out = $outDir.'/result.'.($image ? 'jpg' : 'mp4');
        if ($image) {
            $tail = ['-map', "[{$current}]", '-frames:v', '1', '-q:v', '2', $out];
        } else {
            $filters[] = "[{$current}]format=yuv420p[v]";
            $tail = ['-map', '[v]'];
            if ($audio) {
                array_push($args, '-i', $audio);
                $filters[] = "[{$next}:a]loudnorm,afade=t=out:st=".round(max(0, $total - 1), 3).':d=1[a]';
                array_push($tail, '-map', '[a]', '-c:a', 'aac', '-b:a', '160k');
            } else {
                $tail[] = '-an';
            }
            array_push($tail, '-c:v', 'libx264', '-preset', 'medium', '-crf', '21', '-r', (string) $fps, '-movflags', '+faststart', '-t', (string) round($total, 3), $out);
        }

        $run = Process::timeout(900)->run([config('creative.ffmpeg_bin'), '-y', '-hide_banner', '-loglevel', 'error', ...$args, '-filter_complex', implode(';', $filters), ...$tail]);
        if (! $run->successful() || ! is_file($out)) {
            throw new RuntimeException('FFmpeg failed: '.mb_substr(trim($run->errorOutput()), -600));
        }

        return $out;
    }

    public static function isVideo(string $file): bool
    {
        return in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['mp4', 'mov', 'webm', 'mkv'], true);
    }

    private function duration(string $file): float
    {
        return (float) trim(Process::timeout(30)->run([config('creative.ffprobe_bin'), '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $file])->output());
    }

    /** A transparent frame-sized PNG with the text in a brand-coloured label at the top, centre or bottom. */
    private function textPng(string $text, string $position, int $w, int $h, string $base): string
    {
        $align = ['top' => 'flex-start', 'center' => 'center', 'bottom' => 'flex-end'][$position] ?? 'flex-end';
        $size = (int) round($w * 0.06);
        // the storefront's own fonts (Cairo, Baloo Bhaijaan 2: resources/fonts), so the text looks the same on a worker that has neither installed
        $html = '<!doctype html><html><head><meta charset="utf-8"><link rel="stylesheet" href="'.e('file://'.resource_path('css/fonts.css')).'">'
            .'<style>html,body{margin:0;width:'.$w.'px;height:'.$h.'px;background:transparent;overflow:hidden}'
            .'body{display:flex;justify-content:center;align-items:'.$align.'}'
            .'div{margin:'.(int) round($h * 0.09).'px 0;max-width:84%;padding:'.(int) round($size * 0.45).'px '.(int) round($size * 0.8).'px;border-radius:'.(int) round($size * 0.5).'px;'
            .'background:'.config('creative.brand_color').';color:#fff;font:800 '.$size.'px/1.35 '.config('creative.text_font').';text-align:center;box-shadow:0 8px 30px rgba(0,0,0,.25)}'
            .'</style></head><body><div dir="auto">'.e($text).'</div></body></html>';
        file_put_contents($base.'.html', $html);
        $run = Process::timeout(60)->run([config('creative.chrome_bin'), '--headless=new', '--disable-gpu', '--hide-scrollbars', '--default-background-color=00000000',
            "--window-size={$w},{$h}", '--screenshot='.$base.'.png', 'file://'.$base.'.html']);
        if (! is_file($base.'.png')) {
            throw new RuntimeException('Could not draw the text (headless Chrome): '.mb_substr(trim($run->errorOutput()), -300));
        }

        return $base.'.png';
    }
}
