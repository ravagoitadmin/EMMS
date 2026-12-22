<?php

namespace Database\Factories;

use App\Models\ArrivalReport;
use App\Models\Equipment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ArrivalReport>
 */
class ArrivalReportFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'asset_id' => Equipment::factory()->equipment(),
            'report_date' => now()->toDateString(),
            'operator_name' => fake()->name(),
            'pulled_out_at' => now()->subDays(3)->toDateString(),
            'arrived_at' => now()->toDateString(),
            'problem_during_operation' => fake()->sentence(),
            'problem_during_travel' => null,
            'damages' => null,
            'reported_by_name' => fake()->name(),
        ];
    }
}
