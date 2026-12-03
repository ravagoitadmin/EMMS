<?php

namespace Database\Factories;

use App\Models\InspectionChecklist;
use App\Models\InspectionChecklistItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InspectionChecklistItem>
 */
class InspectionChecklistItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'inspection_checklist_id' => InspectionChecklist::factory(),
            'appsheet_id' => fake()->unique()->regexify('[0-9a-f]{8}'),
            'name' => strtoupper(fake()->words(4, true)),
            'sort_order' => fake()->numberBetween(1, 50),
        ];
    }
}
