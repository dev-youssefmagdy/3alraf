<?php

namespace App\DataTables;

use App\Models\Governorate;
use Illuminate\Database\Eloquent\Builder;
use Yajra\DataTables\EloquentDataTable;

class GovernorateDataTable extends BaseDataTable
{
    public function query(): Builder
    {
        return Governorate::query()->withCount('cities')->oldest('id');
    }

    public function filters(): array
    {
        return [
            $this->translatedFilter(),
            $this->activeFilter(),
        ];
    }

    public function columns(): array
    {
        return [
            ['data' => 'name_label', 'title' => __('admin.fields.name'), 'orderable' => false],
            ['data' => 'cities_count', 'title' => __('ops.cities'), 'searchable' => false],
            ['data' => 'status', 'title' => __('admin.status'), 'orderable' => false, 'searchable' => false],
            ['data' => 'actions', 'title' => '', 'orderable' => false, 'searchable' => false],
        ];
    }

    protected function tweak(EloquentDataTable $dt): void
    {
        $dt->addColumn('name_label', fn (Governorate $m) => e($m->name))
            ->filterColumn('name_label', fn ($q, $k) => $q->where('name', 'like', "%$k%"))
            ->addColumn('status', fn (Governorate $m) => $this->badge($m->is_active))
            ->addColumn('actions', fn (Governorate $m) => $this->rowActions($m, 'admin.governorates', 'cities'));
    }

    protected function rawColumns(): array
    {
        return ['name_label', 'status', 'actions'];
    }
}
