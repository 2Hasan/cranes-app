<?php

namespace App\Observers;

use App\Models\TireReturn;
use App\Services\TireReturnPoints;

/**
 * Takes back the points of a tire return that is deleted.
 */
class TireReturnObserver
{
    public function __construct(private TireReturnPoints $points) {}

    public function deleted(TireReturn $return): void
    {
        $this->points->forget($return);
    }
}
