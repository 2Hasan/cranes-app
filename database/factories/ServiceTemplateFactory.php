<?php

namespace Database\Factories;

use App\Models\ServiceTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServiceTemplate>
 */
class ServiceTemplateFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'قالب '.fake()->unique()->numerify('###'),
            'interval_days' => 90,
            'interval_km' => 5000,
            'notes' => null,
        ];
    }
}
