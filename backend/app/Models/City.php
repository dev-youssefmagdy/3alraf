<?php

namespace App\Models;

use App\Models\Concerns\HasTranslations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class City extends Model
{
    use HasTranslations, SoftDeletes;

    protected array $translatable = ['name', 'state'];

    protected $fillable = ['country_id', 'governorate_id', 'name', 'state', 'is_active', 'sort_order'];

    protected static function booted(): void
    {
        static::saving(function (self $city) {
            if ($city->isDirty('governorate_id')) {
                $city->state = Governorate::find($city->governorate_id)?->getTranslations('name') ?? [];
            }
        });
    }

    protected function casts(): array
    {
        return ['is_active' => 'bool'];
    }

    /** "Damietta - Faraskur": the governorate with the city (several governorates share a city name), for addresses and invoices. */
    public function getLabelAttribute(): string
    {
        return $this->state && $this->state !== $this->name ? $this->state.' - '.$this->name : (string) $this->name;
    }

    /** Active cities by governorate (its name in the current language, '' = none), in the cities' own order. */
    public static function byState(): Collection
    {
        return static::where('is_active', true)->orderBy('sort_order')->get()->groupBy(fn (self $c) => (string) $c->state);
    }

    public function country()
    {
        return $this->belongsTo(Country::class);
    }

    public function governorate()
    {
        return $this->belongsTo(Governorate::class);
    }

    public function branches()
    {
        return $this->hasMany(Branch::class);
    }

    public function shippingRates()
    {
        return $this->hasMany(ShippingRate::class);
    }
}
