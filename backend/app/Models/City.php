<?php

namespace App\Models;

use App\Models\Concerns\HasTranslations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class City extends Model
{
    use HasTranslations, SoftDeletes;

    protected array $translatable = ['name', 'state'];

    protected $fillable = ['country_id', 'name', 'state', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['is_active' => 'bool'];
    }

    /** "Damietta - Faraskur": the governorate with the city (several governorates share a city name), for addresses and invoices. */
    public function getLabelAttribute(): string
    {
        return $this->state && $this->state !== $this->name ? $this->state.' - '.$this->name : (string) $this->name;
    }

    public function country()
    {
        return $this->belongsTo(Country::class);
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
