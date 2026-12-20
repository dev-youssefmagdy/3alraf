<?php

namespace App\Services\Push;

use App\Jobs\SendPushChunk;
use App\Models\Bundle;
use App\Models\Device;
use App\Models\FlashSale;
use App\Models\Language;
use App\Models\Product;
use App\Models\PushCampaign;
use App\Models\Setting;
use Illuminate\Database\UniqueConstraintViolationException;

/** Broadcast push notifications: written by an admin, or automatic for new flash sales / bundles / products. */
class PushCampaignService
{
    public const AUTO = ['flash_sale', 'bundle', 'new_products'];

    /** @param array<string,string> $title per locale  @param array<string,string> $body per locale */
    public function broadcast(array $title, array $body, ?string $url = null, string $source = 'manual', ?int $subjectId = null): ?PushCampaign
    {
        try {
            $c = PushCampaign::create(['title' => $title, 'body' => $body, 'url' => $url, 'source' => $source, 'subject_id' => $subjectId]);
        } catch (UniqueConstraintViolationException) {
            return null;   // this flash sale / bundle was already announced
        }
        Device::query()->select('id')->chunkById(50, fn ($devices) => SendPushChunk::dispatch($c->id, $devices->modelKeys()));

        return $c;
    }

    /** setting `push_auto` = {flash_sale,bundle,new_products: bool} (default all on). */
    public function autoFlags(): array
    {
        $saved = (array) setting('push_auto', []);

        return collect(self::AUTO)->mapWithKeys(fn ($k) => [$k => (bool) ($saved[$k] ?? true)])->all();
    }

    public function saveAutoFlags(array $flags): void
    {
        Setting::put('push_auto', collect(self::AUTO)->mapWithKeys(fn ($k) => [$k => (bool) ($flags[$k] ?? false)])->all());
    }

    /** Announce what went live in the last 24 h and was not announced yet. Returns the number of campaigns created. */
    public function runAuto(): int
    {
        $on = $this->autoFlags();
        $since = now()->subDay();
        $n = 0;
        if ($on['flash_sale']) {
            foreach (FlashSale::where('is_active', true)->whereBetween('starts_at', [$since, now()])->where('ends_at', '>', now())->get() as $s) {
                $n += (int) (bool) $this->announce('flash_sale', $s->id, 'flash_sale', fn ($l) => trim((string) $s->getTranslation('name', $l)), $this->link('home'));
            }
        }
        if ($on['bundle']) {
            // no start date: switched on (or created) in the last day; the unique index stops a second announcement after later edits
            $bundles = Bundle::live()->where(fn ($q) => $q->where('starts_at', '>=', $since)->orWhere(fn ($q) => $q->whereNull('starts_at')->where('updated_at', '>=', $since)))->get();
            foreach ($bundles as $b) {
                $n += (int) (bool) $this->announce('bundle', $b->id, 'bundle', fn ($l) => trim((string) $b->getTranslation('name', $l)), $this->link('bundle.show', $b->slug));
            }
        }
        // one digest a day at most, however many products were added
        if ($on['new_products'] && ! PushCampaign::where('source', 'new_products')->where('created_at', '>=', $since)->exists()) {
            $new = Product::where('is_active', true)->where('created_at', '>=', $since)->latest()->get();
            if ($first = $new->first()) {
                $n += (int) (bool) $this->announce('new_products', null, $new->count() > 1 ? 'new_products' : 'new_product', fn ($l) => trim((string) $first->getTranslation('name', $l)), $this->link('home'), $new->count() - 1);
            }
        }

        return $n;
    }

    // shortcut: one link per campaign, in the store's main language; store a link per locale if English-first shoppers complain
    private function link(string $route, ?string $slug = null): string
    {
        return route("storefront.{$route}", array_filter(['locale' => config('app.locale'), 'slug' => $slug]));
    }

    /** @param callable(string):string $name the subject's name in a locale */
    private function announce(string $source, ?int $subjectId, string $langKey, callable $name, string $url, int $more = 0): ?PushCampaign
    {
        $title = $body = [];
        foreach (Language::activeList()->pluck('code') as $l) {
            $title[$l] = __("push.auto.{$langKey}.title", [], $l);
            $body[$l] = __("push.auto.{$langKey}.body", ['name' => $name($l), 'more' => $more], $l);
        }

        return $this->broadcast($title, $body, $url, $source, $subjectId);
    }
}
