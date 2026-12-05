<?php

namespace App\Services;

use App\Enums\MaintenanceType;
use App\Models\Crane;
use App\Models\MaintenanceRecord;
use App\Models\ServicePlan;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class ServiceRecorder
{
    /**
     * Suggests when a plan is due again, counted from the service done today.
     *
     * @return array{next_service_date: ?string, next_service_km: ?int}
     */
    public function suggestedNext(ServicePlan $plan, int $currentKm): array
    {
        return [
            'next_service_date' => $plan->interval_days ? now()->addDays($plan->interval_days)->toDateString() : null,
            'next_service_km' => $plan->interval_km ? $currentKm + $plan->interval_km : null,
        ];
    }

    /**
     * Logs a periodic service done today for one of the crane's plans. The date and meter given
     * are when it is due again; at least one of them is needed. The odometer itself is not changed.
     *
     * @throws ValidationException
     */
    public function record(
        Crane $crane,
        ServicePlan $plan,
        ?Carbon $nextServiceDate,
        ?int $nextServiceKm,
        User $recorder,
        ?string $technicianName = null,
    ): MaintenanceRecord {
        if ((int) $plan->crane_id !== (int) $crane->getKey()) {
            throw ValidationException::withMessages(['service_plan_id' => 'هذا السيرفس ليس تابعاً لهذه الرافعة.']);
        }

        if ($nextServiceDate === null && $nextServiceKm === null) {
            throw ValidationException::withMessages([
                'next_service_date' => 'حدد موعد الصيانة القادمة بالتاريخ أو بالكيلومتر.',
            ]);
        }

        return MaintenanceRecord::create([
            'crane_id' => $crane->getKey(),
            'service_plan_id' => $plan->getKey(),
            'created_by' => $recorder->getKey(),
            'technician_name' => $technicianName,
            'type' => MaintenanceType::Periodic,
            'performed_on' => now()->toDateString(),
            'km' => $crane->fresh()->current_km,
            'next_service_date' => $nextServiceDate?->toDateString(),
            'next_service_km' => $nextServiceKm,
            'description' => 'سيرفس: '.$plan->name,
        ]);
    }
}
