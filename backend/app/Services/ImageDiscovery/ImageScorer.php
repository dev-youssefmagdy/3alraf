<?php

namespace App\Services\ImageDiscovery;

use App\Services\ImageSearch\EmbedderClient;
use App\Services\ImageSearch\EmbedderUnavailableException;
use App\Services\ImageSearch\ImageSearchService;
use App\Services\ImageSearch\InvalidImageException;
use App\Services\Llm\FreeLlmClient;
use App\Services\Llm\LlmUnavailableException;
use App\Services\ProductAi\ProductIdentifier;
use App\Services\ProductAi\WebSearchService;
use InvalidArgumentException;

/**
 * Scores one web picture against the product's current photo (docs/IMAGE_DISCOVERY.md §Scoring). Every part is 0-100:
 * match (embedder cosine, averaged with the vision model's "same product" when it answered), color and professional (vision model),
 * resolution, sharpness and background (measured locally with GD). Parts that could not be measured are left out of the total.
 */
class ImageScorer
{
    private const JUDGE = <<<'TXT'
Image 1 is our current photo of a product. Image 2 is a picture found online.
Answer with JSON only: {"same_product":0-100,"color_material":0-100,"professional":0-100,"watermark":true|false}
same_product: how sure you are that image 2 shows the EXACT same product and model, not just a similar one.
color_material: how well the colour and material in image 2 match image 1.
professional: quality of image 2 as a shop product photo (lighting, framing, clean look).
watermark: image 2 has a visible watermark, shop logo or text laid over it.
TXT;

    public function __construct(private EmbedderClient $embedder, private FreeLlmClient $llm) {}

    /** @return list<float>|null null when the embedder is down or cannot read the picture */
    public function embedding(string $bytes): ?array
    {
        try {
            return $this->embedder->embed($bytes)->floats();
        } catch (EmbedderUnavailableException|InvalidImageException) {
            return null;
        }
    }

    public static function cosine(array $a, array $b): float
    {
        $dot = $na = $nb = 0.0;
        foreach ($a as $i => $x) {
            $y = $b[$i] ?? 0.0;
            $dot += $x * $y;
            $na += $x * $x;
            $nb += $y * $y;
        }

        return $na > 0 && $nb > 0 ? $dot / sqrt($na * $nb) : 0.0;
    }

    /**
     * Local measures; null when the bytes are not a supported picture.
     *
     * @return array{width:int,height:int,resolution:int,sharpness:int,background:int}|null
     */
    public static function measure(string $bytes): ?array
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info['mime'] ?? '', (array) config('images.allowed_mimes'), true) || ! ($im = @imagecreatefromstring($bytes))) {
            return null;
        }
        imagepalettetotruecolor($im);
        [$w, $h] = [imagesx($im), imagesy($im)];
        $luma = function (\GdImage $g, int $x, int $y): int {
            $c = imagecolorat($g, $x, $y);

            return (int) (((($c >> 16) & 255) * 299 + (($c >> 8) & 255) * 587 + ($c & 255) * 114) / 1000);
        };

        // Sharpness: edge strength at the picture's own scale, in a centre crop. The mean of the strongest 10% of neighbour differences
        // ignores flat backgrounds; a blurred or upscaled picture has no strong edges. A heuristic, not a lab measure.
        $side = min($w, $h, 384);
        [$x0, $y0] = [intdiv($w - $side, 2), intdiv($h - $side, 2)];
        $diffs = [];
        for ($y = 0; $y < $side - 2; $y += 2) {
            for ($x = 0; $x < $side - 2; $x += 2) {
                $diffs[] = abs($luma($im, $x0 + $x, $y0 + $y) - $luma($im, $x0 + $x + 1, $y0 + $y));
            }
        }
        rsort($diffs);
        $top = array_slice($diffs, 0, max(1, intdiv(count($diffs), 10)));
        $sharpness = (int) round(min(1.0, (array_sum($top) / count($top)) / 40) * 100);

        // Background: share of border pixels that are near white or transparent (a clean studio / cut-out picture).
        $small = imagescale($im, 64, 64);
        $clean = $n = 0;
        for ($i = 0; $i < 64; $i++) {
            foreach ([[$i, 0], [$i, 63], [0, $i], [63, $i]] as [$x, $y]) {
                $c = imagecolorat($small, $x, $y);
                $n++;
                $clean += ((($c >> 24) & 127) >= 100 || min(($c >> 16) & 255, ($c >> 8) & 255, $c & 255) >= 235) ? 1 : 0;
            }
        }

        return ['width' => $w, 'height' => $h, 'sharpness' => $sharpness, 'background' => (int) round($clean / $n * 100),
            'resolution' => (int) round(min(1.0, min($w, $h) / max(1, (int) config('image_discovery.full_resolution', 1200))) * 100)];
    }

    /**
     * A vision model compares the candidate with the current photo. Null when no model answered.
     *
     * @return array{same_product:int,color_material:int,professional:int,watermark:bool}|null
     */
    public function judge(string $current, string $candidate): ?array
    {
        try {
            [$data] = $this->llm->chatJson([['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => self::JUDGE],
                FreeLlmClient::imagePart(ProductIdentifier::prepare($current), 'image/jpeg'),
                FreeLlmClient::imagePart(ProductIdentifier::prepare($candidate), 'image/jpeg'),
            ]]], 'vision', fn (array $json) => self::validateJudge($json), ['max_tokens' => 200, 'budget' => 40]);

            return $data;
        } catch (LlmUnavailableException|InvalidArgumentException) {
            return null;
        }
    }

    public static function validateJudge(array $json): ?array
    {
        $out = [];
        foreach (['same_product', 'color_material', 'professional'] as $k) {
            if (! is_numeric($json[$k] ?? null)) {
                return null;
            }
            $out[$k] = (int) max(0, min(100, round((float) $json[$k])));
        }

        return $out + ['watermark' => filter_var($json['watermark'] ?? false, FILTER_VALIDATE_BOOL)];
    }

    /**
     * The parts shown in the admin gallery, and the total.
     *
     * @param  array{resolution:int,sharpness:int,background:int}  $measure
     * @return array{0: array<string,int>, 1: int}
     */
    public static function total(array $measure, ?float $similarity, ?array $judge): array
    {
        $match = array_filter([$similarity === null ? null : ImageSearchService::strength($similarity), $judge['same_product'] ?? null], fn ($v) => $v !== null);
        $parts = array_filter(['match' => $match ? (int) round(array_sum($match) / count($match)) : null, 'color' => $judge['color_material'] ?? null,
            'resolution' => $measure['resolution'], 'sharpness' => $measure['sharpness'], 'background' => $measure['background'],
            'professional' => $judge['professional'] ?? null], fn ($v) => $v !== null);
        $sum = $weight = 0;
        foreach ($parts as $k => $v) {
            $w = (int) config("image_discovery.weights.$k", 0);
            $sum += $v * $w;
            $weight += $w;
        }

        return [$parts, $weight ? (int) round($sum / $weight) : 0];
    }

    /** unknown | restricted | trusted, from the page the picture is on (else the picture's own host). */
    public static function license(string $imageUrl, ?string $pageUrl, bool $watermark = false): string
    {
        $in = function (string $list) use ($imageUrl, $pageUrl): bool {
            foreach (array_filter([$pageUrl, $imageUrl]) as $url) {
                $host = WebSearchService::domain($url);
                foreach ((array) config("image_discovery.$list") as $d) {
                    if ($host === $d || str_ends_with($host, '.'.$d)) {
                        return true;
                    }
                }
            }

            return false;
        };

        return match (true) {
            $watermark || $in('restricted_domains') => 'restricted',
            $pageUrl !== null && $in('trusted_domains') => 'trusted',
            default => 'unknown',
        };
    }
}
