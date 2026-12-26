<?php

namespace App\Services;

use App\Repositories\Contracts\GovernorateRepositoryInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class GovernorateService extends CrudService
{
    public function __construct(GovernorateRepositoryInterface $repo)
    {
        parent::__construct($repo);
    }

    /** The name goes to its cities too; switching the governorate on or off switches all of its cities. */
    public function update(Model $model, object $dto): Model
    {
        return DB::transaction(function () use ($model, $dto) {
            $was = $model->is_active;
            $model = parent::update($model, $dto);
            $model->cities()->withTrashed()->get()->each->update(['state' => $model->getTranslations('name')]);
            if ($was !== $model->is_active) {
                $model->cities()->update(['is_active' => $model->is_active]);
            }

            return $model;
        });
    }

    protected function guardDelete(Model $model): void
    {
        if ($model->cities()->exists()) {
            $this->block('ops.governorate_in_use');
        }
    }
}
