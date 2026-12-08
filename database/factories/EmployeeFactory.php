<?php

namespace Database\Factories;

use App\Enums\EmployeeStatus;
use App\Enums\WorkType;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Employee>
 */
class EmployeeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_number' => fake()->unique()->numerify('####'),
            'full_name' => fake()->name(),
            'job_title' => fake()->jobTitle(),
            'work_type' => WorkType::Shift,
            'status' => EmployeeStatus::Active,
            'start_date' => fake()->date(),
        ];
    }

    public function day(): static
    {
        return $this->state(fn (): array => ['work_type' => WorkType::Day]);
    }

    public function suspended(): static
    {
        return $this->state(fn (): array => ['status' => EmployeeStatus::Suspended]);
    }
}
