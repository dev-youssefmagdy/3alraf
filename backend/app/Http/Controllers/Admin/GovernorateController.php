<?php

namespace App\Http\Controllers\Admin;

use App\DataTables\GovernorateDataTable;
use App\DTOs\GovernorateData;
use App\Http\Requests\Admin\GovernorateRequest;
use App\Models\Governorate;
use App\Services\GovernorateService;
use Illuminate\Database\Eloquent\Model;

class GovernorateController extends ResourceController
{
    protected static string $perm = 'cities'; // whoever manages cities manages their governorates

    protected static string $routeBase = 'admin.governorates';

    protected static string $view = 'admin.governorates';

    protected static string $titleKey = 'ops.governorates';

    protected static string $requestClass = GovernorateRequest::class;

    protected static string $dtoClass = GovernorateData::class;

    protected static string $tableClass = GovernorateDataTable::class;

    public function __construct(GovernorateService $service)
    {
        parent::__construct($service);
    }

    protected function blank(): Model
    {
        return new Governorate(['is_active' => true]);
    }
}
