<?php

namespace App\Observers;

use App\Models\TireReturn;
use App\Models\TireTransfer;
use App\Services\TirePoints;

/**
 * Takes back the points of a tire transfer or return that is deleted.
 */
class TirePointsObserver
{
    public function __construct(private TirePoints $points) {}

    public function deleted(TireTransfer|TireReturn $movement): void
    {
        $this->points->forget($movement);
    }
}
