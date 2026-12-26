<?php

namespace App\Repositories\Eloquent;

use App\Models\Governorate;
use App\Repositories\Contracts\GovernorateRepositoryInterface;

class GovernorateRepository extends BaseRepository implements GovernorateRepositoryInterface
{
    protected string $model = Governorate::class;
}
