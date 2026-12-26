<?php

namespace App\Models;

use App\Models\Concerns\HasTranslations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ShippingCompany extends Model
{
    use HasTranslations, SoftDeletes;

    protected array $translatable = ['name'];

    protected $fillable = ['name', 'is_active', 'sort_order', 'absorb_type', 'absorb_value'];

    protected function casts(): array
    {
        return ['is_active' => 'bool', 'absorb_value' => 'decimal:2'];
    }

    public function rates()
    {
        return $this->hasMany(ShippingRate::class);
    }
}
