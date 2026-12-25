<?php

namespace App\Http\Controllers\Admin;

use App\DataTables\ShippingCompanyDataTable;
use App\DTOs\ShippingCompanyData;
use App\Http\Requests\Admin\ShippingCompanyRequest;
use App\Models\City;
use App\Models\ShippingCompany;
use App\Services\ShippingCompanyService;
use Illuminate\Database\Eloquent\Model;

class ShippingCompanyController extends ResourceController
{
    protected static string $perm = 'shipping';
    protected static string $routeBase = 'admin.shipping-companies';
    protected static string $view = 'admin.shipping-companies';
    protected static string $titleKey = 'ops.shipping_companies';
    protected static string $requestClass = ShippingCompanyRequest::class;
    protected static string $dtoClass = ShippingCompanyData::class;
    protected static string $tableClass = ShippingCompanyDataTable::class;

    public function __construct(ShippingCompanyService $service)
    {
        parent::__construct($service);
    }

    protected function blank(): Model
    {
        return new ShippingCompany(['is_active' => true, 'sort_order' => 0]);
    }

    protected function formData(Model $model): array
    {
        $model->load('rates');

        $states = City::byState();

        return [
            'rows' => $this->service->formRows($model),
            // what a price row can stand for: a whole governorate first, then each city
            'cities' => $states->keys()->filter()->mapWithKeys(fn ($s) => ["state:$s" => __('ops.all_cities_of', ['state' => $s])])->all()
                + $states->flatten(1)->mapWithKeys(fn ($c) => [$c->id => $c->label])->all(),
        ];
    }
}
