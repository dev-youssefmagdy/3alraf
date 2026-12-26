<?php

namespace App\Services;

use App\Enums\DiscountType;
use App\Models\City;
use App\Repositories\Contracts\ShippingCompanyRepositoryInterface;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ShippingCompanyService extends CrudService
{
    public function __construct(ShippingCompanyRepositoryInterface $repo)
    {
        parent::__construct($repo);
    }

    public function create(object $dto): Model
    {
        return DB::transaction(function () use ($dto) {
            $company = $this->repo->create($dto->toArray());
            $this->syncRates($company, $dto->rates);

            return $company;
        });
    }

    public function update(Model $model, object $dto): Model
    {
        return DB::transaction(function () use ($model, $dto) {
            $company = $this->repo->update($model, $dto->toArray());
            $this->syncRates($company, $dto->rates);

            return $company;
        });
    }

    /**
     * The price list as the form's rows: a governorate whose active cities are all priced is one "state:<governorate>" row with its most
     * common figures, followed by the cities that differ; any other rate is a row of its own.
     */
    public function formRows(Model $company): array
    {
        $f = ['price', 'cost', 'absorb_type', 'absorb_value', 'free_over', 'min_order', 'eta_min_days', 'eta_max_days', 'supports_cod'];
        $rates = $company->rates->keyBy('city_id');
        $rows = [];
        foreach (City::byState() as $state => $cities) {
            $own = $cities->map(fn ($c) => $rates->pull($c->id))->filter()->values();
            if ($state !== '' && $own->count() === $cities->count()) {
                $sig = fn ($r) => json_encode($r->only($f));
                $top = $own->countBy($sig)->sortDesc()->keys()->first();
                $rows[] = ['city_id' => "state:$state"] + $own->first(fn ($r) => $sig($r) === $top)->only($f);
                $own = $own->reject(fn ($r) => $sig($r) === $top);
            }
            array_push($rows, ...$own->map->only(['city_id', ...$f])->values());
        }

        return [...$rows, ...$rates->map->only(['city_id', ...$f])->values()];   // what is left: cities that are no longer active
    }

    /**
     * Per-city price list: replace the set (unique company+city). A "state:<governorate>" row prices every active city of the
     * governorate that has no row of its own.
     * shortcut: a city added to the governorate later has no price until its row is added here; price by governorate in the table
     * itself if cities start changing often.
     */
    private function syncRates(Model $company, array $rates): void
    {
        $company->rates()->delete();
        $own = array_filter(array_column($rates, 'city_id'), 'is_int');
        $byState = City::byState();
        foreach ($rates as $rate) {
            $rate['price'] = $this->customerPrice($company, $rate);
            $ids = is_int($rate['city_id']) ? [$rate['city_id']] : $byState->get(substr($rate['city_id'], 6), collect())->pluck('id')->diff($own)->all();
            foreach ($ids as $id) {
                $company->rates()->create(['city_id' => $id] + $rate);
            }
        }
    }

    /**
     * What the customer pays: carrier cost − the store's share (the row's own rule, else the company's), or the typed price when there is
     * no rule. Stored in `price`, so checkout, POS, reports and the ledger keep reading one figure. See docs/CALCULATIONS.md step 2.
     */
    private function customerPrice(Model $company, array $rate): string
    {
        $rule = $rate['absorb_type'] ? $rate : $company->only(['absorb_type', 'absorb_value']);
        if (! $rule['absorb_type']) {
            return $rate['price'];
        }
        $cost = Money::round($rate['cost']);
        $value = Money::round($rule['absorb_value']);   // as stored, so the next save gives the same price
        $share = $rule['absorb_type'] === DiscountType::PERCENT->value ? Money::percent($cost, $value) : Money::min($value, $cost);

        return Money::sub($cost, $share);
    }
}
