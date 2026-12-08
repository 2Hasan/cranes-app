<?php

namespace App\Observers;

use App\Models\TireReturn;
use App\Services\TireReturnPoints;

/**
 * Keeps points in step with tire returns without touching the tire module's own code or forms.
 */
class TireReturnObserver
{
    public function __construct(private TireReturnPoints $points) {}

    public function created(TireReturn $return): void
    {
        $this->points->record($return);
    }

    public function deleted(TireReturn $return): void
    {
        $this->points->forget($return);
    }
}
