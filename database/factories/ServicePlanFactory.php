<?php

namespace Database\Factories;

use App\Models\Crane;
use App\Models\ServicePlan;
use App\Models\ServiceTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServicePlan>
 */
class ServicePlanFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'crane_id' => Crane::factory(),
            'service_template_id' => null,
            'name' => 'سيرفس دوري',
            'interval_days' => 90,
            'interval_km' => 5000,
            'last_service_date' => now()->subDays(30)->toDateString(),
            'last_service_km' => 0,
        ];
    }

    public function fromTemplate(ServiceTemplate $template): static
    {
        return $this->state(fn (): array => [
            'service_template_id' => $template->getKey(),
            'name' => $template->name,
            'interval_days' => $template->interval_days,
            'interval_km' => $template->interval_km,
        ]);
    }
}
