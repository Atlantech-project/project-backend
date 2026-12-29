<?php

namespace Database\Factories\Recommendation;

use App\Modules\Recommendation\Enums\SolverRunTriggerType;
use App\Modules\Recommendation\Models\Part2HeldTrigger;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A held NEW_REQUEST trigger. Tests that send it pass the ids of real requests.
 *
 * @extends Factory<Part2HeldTrigger>
 */
class Part2HeldTriggerFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'trigger_type' => SolverRunTriggerType::NewRequest,
            'berthing_request_ids' => [fake()->numberBetween(1, 1_000_000)],
            'requested_by_user_id' => null,
            'changed_resources' => null,
            'operational_plan_id' => null,
            'context_note' => null,
        ];
    }
}
