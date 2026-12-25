<?php

namespace App\Console\Commands;

use App\DTOs\Marketing\SuggestionInput;
use App\Enums\Marketing\SuggestionSource;
use App\Enums\Marketing\SuggestionTypeKey;
use App\Models\Marketer;
use App\Models\MarketingSuggestion;
use App\Models\Product;
use App\Services\Images\ImageOptimizer;
use App\Services\Images\InvalidImageException;
use App\Services\Marketing\Suggestions\SuggestionActor;
use App\Services\Marketing\Suggestions\SuggestionEngine;
use App\Services\Marketing\Suggestions\SuggestionImages;
use App\Services\Marketing\Suggestions\Types\ProductUpdateSuggestionType;
use App\Support\Marketing\MarketingPermissions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

/**
 * Bulk draft of product image suggestions (owner decision: new pictures are offered as ADDITIONS and he decides on each one). Reads a JSON
 * list of rows {key, product_id, title, images[] (image files on this server), reasoning?} and makes each one a PENDING `product_update`
 * suggestion that only adds the images to the product's gallery: nothing is removed or replaced, the main image and the variant images
 * stay, and nothing changes in the store until a person approves the suggestion in the Suggestions Center.
 * `key` is the row's own stable id: a row imported before is skipped, whatever happened to its suggestion since (applied, rejected, edited).
 */
class ImportImageSuggestions extends Command
{
    private const WORKFLOW = 'image-import';

    /** Hundreds of suggestions are reviewed at the owner's own pace: the default expiry (60 days) would close them unread. */
    private const KEEP_DAYS = 180;

    protected $signature = 'marketing:import-image-suggestions {file : JSON file with the list of rows} {--dry-run : validate and print the summary, write nothing}';

    protected $description = 'Import product image suggestions (gallery additions, pending review; idempotent on each row\'s key)';

    public function handle(SuggestionEngine $engine, SuggestionImages $images, ImageOptimizer $optimizer): int
    {
        app()->setLocale('en');
        $rows = is_file($file = (string) $this->argument('file')) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            $this->error('The file must be a JSON list of rows.');

            return self::FAILURE;
        }
        $by = Marketer::role(MarketingPermissions::OWNER_ROLE)->where('is_active', true)->orderBy('id')->first();
        if (! $by) {
            $this->error('No active marketer-owner account to file the suggestions under (php artisan marketer:create --owner).');

            return self::FAILURE;
        }
        $imported = MarketingSuggestion::query()->where('type', SuggestionTypeKey::PRODUCT_UPDATE)->where('source_meta->workflow', self::WORKFLOW)
            ->get(['id', 'source_meta'])->keyBy(fn (MarketingSuggestion $s) => (string) ($s->source_meta['import_key'] ?? ''));
        $products = Product::query()->pluck('id')->flip();

        $items = [];
        $errors = [];
        $skipped = 0;
        foreach ($rows as $i => $row) {
            $key = is_array($row) && is_string($row['key'] ?? null) ? $row['key'] : '';
            if ($key !== '' && $imported->has($key)) {
                $skipped++;

                continue;
            }
            $rowErrors = is_array($row) ? Validator::make($row, [
                'key' => ['required', 'string', 'max:100'], 'product_id' => ['required', 'integer', 'min:1'], 'title' => ['required', 'string', 'min:3', 'max:200'],
                'images' => ['required', 'array', 'min:1', 'max:'.ProductUpdateSuggestionType::MAX_IMAGES], 'images.*' => ['required', 'string', 'distinct'],
                'reasoning' => ['nullable', 'string', 'max:5000'],
            ])->errors()->all() : ['not an object'];
            if (! $rowErrors) {
                isset($items[$key]) && $rowErrors[] = 'the same key is used by an earlier row';
                $products->has($row['product_id']) || $rowErrors[] = "product #{$row['product_id']} does not exist";
                foreach ($row['images'] as $path) {
                    try {
                        $optimizer->inspect($path);   // missing, unreadable, too large or not an image: found here, before anything is written
                    } catch (InvalidImageException $e) {
                        $rowErrors[] = "{$path}: ".$e->getMessage();
                    }
                }
            }
            foreach ($rowErrors as $e) {
                $errors[] = 'Row '.($i + 1).($key !== '' ? " [{$key}]" : '').": {$e}";
            }
            $rowErrors || $items[$key] = $row;
        }

        $this->line('Rows: '.count($rows).', new: '.count($items).', imported before (skipped): '.$skipped.', images to add: '.array_sum(array_map(fn (array $r) => count($r['images']), $items)));
        if ($errors) {
            array_map(fn (string $e) => $this->error($e), $errors);
            $this->error(count($errors).' error(s): nothing was imported.');

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            $this->info('Dry run: the file is valid, nothing was written.');

            return self::SUCCESS;
        }

        $created = $failed = 0;
        foreach ($items as $key => $row) {
            try {
                $add = [];
                foreach ($row['images'] as $path) {
                    $img = $images->stageFile($path);
                    if (isset($img['error'])) {
                        throw new RuntimeException("{$path}: ".__('marketing.suggestions.image_errors.'.$img['error']));
                    }
                    $add[] = ['url' => $img['url']];
                }
                $engine->create(SuggestionInput::fromArray(SuggestionTypeKey::PRODUCT_UPDATE->value, ['title' => trim($row['title']), 'reasoning' => $row['reasoning'] ?? null,
                    'target_entity_type' => 'product', 'target_entity_id' => $row['product_id'], 'payload' => ['images_add' => $add],
                    'expires_at' => now()->addDays(self::KEEP_DAYS)->toDateTimeString(), 'source_meta' => ['workflow' => self::WORKFLOW, 'import_key' => $key]],
                    SuggestionSource::SCHEDULED->value), SuggestionActor::marketer($by));
                $created++;
            } catch (Throwable $e) {
                $failed++;
                $this->error("[{$key}] ".$e->getMessage());
            }
        }
        $this->info("Created: {$created}, failed: {$failed}");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
