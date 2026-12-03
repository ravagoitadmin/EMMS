<?php

namespace Database\Factories;

use App\Models\InspectionChecklist;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InspectionChecklist>
 */
class InspectionChecklistFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'appsheet_id' => fake()->unique()->regexify('[0-9a-f]{8}'),
            'name' => strtoupper(fake()->words(3, true)).' CHECKLIST',
            'type' => 'poi',
            'department_code' => 'MECH',
        ];
    }
}
