<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WorkShift> */
class WorkShiftFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'code' => strtoupper(fake()->unique()->bothify('SHIFT-??###')),
            'name' => 'Day shift',
            'timezone' => 'Asia/Manila',
            'starts_at' => '08:00',
            'ends_at' => '17:00',
            'ends_next_day' => false,
            'work_date_attribution' => 'start',
            'holiday_rest_day' => 'both',
            'working_days' => [1, 2, 3, 4, 5],
            'breaks' => [],
        ];
    }

    public function overnight(): static
    {
        return $this->state(['name' => 'Night shift', 'starts_at' => '22:00', 'ends_at' => '06:00', 'ends_next_day' => true]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
