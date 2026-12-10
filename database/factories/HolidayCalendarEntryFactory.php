<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\HolidayCalendarEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HolidayCalendarEntry> */
class HolidayCalendarEntryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'date' => '2027-02-01',
            'label' => 'Test company holiday',
            'classification' => 'Company closure',
            'source' => 'Test policy',
        ];
    }
}
